<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Search;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\ApiProtectionException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidLimitQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidPageQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidSortQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\QueryLimitExceededException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\SearchRequestException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\InvalidCriteriaIdsException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\AggregationParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\AssociationIdPathNormalizer;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\QueryStringParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\CountSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;

#[Package('framework')]
class RequestCriteriaBuilder
{
    /**
     * State indicating that no explicit limit was provided in the request.
     * When this state is set, the criteria limit comes from a static fallback value,
     * and dynamic system configuration should be preferred instead.
     */
    public const STATE_NO_EXPLICIT_LIMIT_IN_REQUEST = 'no-explicit-limit-in-request';

    final public const KNOWN_FIELDS = [
        'ids',
        'total-count-mode',
        'limit',
        'page',
        'includes',
        'excludes',
        'filter',
        'grouping',
        'post-filter',
        'query',
        'term',
        'sort',
        'aggregations',
        'associations',
        'fields',
    ];

    private const TOTAL_COUNT_MODE_MAPPING = [
        'none' => Criteria::TOTAL_COUNT_MODE_NONE,
        'exact' => Criteria::TOTAL_COUNT_MODE_EXACT,
        'next-pages' => Criteria::TOTAL_COUNT_MODE_NEXT_PAGES,
    ];

    /**
     * @internal
     */
    public function __construct(
        private readonly AggregationParser $aggregationParser,
        private readonly ApiCriteriaValidator $validator,
        private readonly CriteriaArrayConverter $converter,
        private readonly CompressedCriteriaDecoder $compressedCriteriaDecoder,
        private readonly ?int $maxLimit = null,
    ) {
    }

    public function handleRequest(Request $request, Criteria $criteria, EntityDefinition $definition, Context $context): Criteria
    {
        $criteria = $this->fromArray($this->getPayload($request), $criteria, $definition, $context);

        // @deprecated tag:v6.8.0 - switch the default to 0
        if ($request->headers->get(PlatformRequest::HEADER_INCLUDE_SEARCH_INFO, '1') === '0') {
            $criteria->addState(Criteria::STATE_DISABLE_SEARCH_INFO);
        }

        return $criteria;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Criteria $criteria): array
    {
        return $this->converter->convert($criteria);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function fromArray(array $payload, Criteria $criteria, EntityDefinition $definition, Context $context): Criteria
    {
        return $this->parse($payload, $criteria, $definition, $context, $this->maxLimit);
    }

    public function addTotalCountMode(string $totalCountMode, Criteria $criteria): void
    {
        if (is_numeric($totalCountMode)) {
            $criteria->setTotalCountMode((int) $totalCountMode);

            // total count is out of bounds
            if ($criteria->getTotalCountMode() > 2 || $criteria->getTotalCountMode() < 0) {
                $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);
            }
        } else {
            $criteria->setTotalCountMode(self::TOTAL_COUNT_MODE_MAPPING[$totalCountMode] ?? Criteria::TOTAL_COUNT_MODE_NONE);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getPayload(Request $request): array
    {
        if (!$request->isMethod(Request::METHOD_GET)) {
            return $request->request->all();
        }

        $payload = $request->query->all();

        if (!$request->query->has('_criteria')) {
            return $payload;
        }

        // a field of the _criteria parameter replaces the individual query parameter of the same name as a whole,
        // individual query parameters that are not part of it are kept
        $payload = array_replace(
            $payload,
            $this->compressedCriteriaDecoder->decode((string) $request->query->get('_criteria'))
        );
        unset($payload['_criteria']);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function parse(array $payload, Criteria $criteria, EntityDefinition $definition, Context $context, ?int $maxLimit): Criteria
    {
        $searchException = new SearchRequestException();

        if (isset($payload['ids'])) {
            if (\is_string($payload['ids'])) {
                $ids = array_filter(explode('|', $payload['ids']));
            } else {
                $ids = $payload['ids'];
            }

            try {
                $criteria->setIds($ids);
            } catch (InvalidCriteriaIdsException $e) {
                throw DataAbstractionLayerException::invalidApiCriteriaIds($e);
            }

            $criteria->setLimit(null);
        } else {
            if (isset($payload['total-count-mode'])) {
                $this->addTotalCountMode((string) $payload['total-count-mode'], $criteria);
            }

            if (isset($payload['limit'])) {
                $this->addLimit($payload['limit'], $criteria, $searchException, $maxLimit);
            }

            if ($criteria->getLimit() === null && $maxLimit !== null) {
                $criteria->setLimit($maxLimit);
                $criteria->addState(self::STATE_NO_EXPLICIT_LIMIT_IN_REQUEST);

                if (
                    Feature::isActive('v6.8.0.0')
                    && !isset($payload['total-count-mode'])
                    && $criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_NONE
                ) {
                    $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
                }
            }

            if (isset($payload['page'])) {
                $this->setPage($payload['page'], $criteria, $searchException);
            }
        }

        if (isset($payload['includes'])) {
            if (!\is_array($payload['includes'])) {
                throw DataAbstractionLayerException::expectedArrayWithType(
                    'includes',
                    \gettype($payload['includes'])
                );
            }
            $criteria->setIncludes($payload['includes']);
        }

        if (isset($payload['excludes'])) {
            if (!\is_array($payload['excludes'])) {
                throw DataAbstractionLayerException::expectedArrayWithType(
                    'excludes',
                    \gettype($payload['excludes'])
                );
            }
            $criteria->setExcludes($payload['excludes']);
        }

        if (isset($payload['filter'])) {
            $this->addFilter($definition, $payload['filter'], $criteria, $searchException);
        }

        if (isset($payload['grouping'])) {
            if (!\is_array($payload['grouping'])) {
                throw DataAbstractionLayerException::expectedArrayWithType('grouping', \gettype($payload['grouping']));
            }

            foreach ($payload['grouping'] as $i => $groupField) {
                if (!\is_string($groupField) || $groupField === '') {
                    throw DataAbstractionLayerException::invalidGroupingQuery('The "grouping" parameter needs to be a list of field names', '/grouping/' . $i);
                }

                $criteria->addGroupField(new FieldGrouping($groupField));
            }
        }

        if (isset($payload['post-filter'])) {
            $this->addPostFilter($definition, $payload['post-filter'], $criteria, $searchException);
        }

        if (isset($payload['query']) && \is_array($payload['query'])) {
            foreach ($payload['query'] as $query) {
                if (!\is_array($query)) {
                    continue;
                }

                $parsedQuery = QueryStringParser::fromArray($definition, $query['query'] ?? [], $searchException);
                $score = $query['score'] ?? 1;
                $scoreField = $query['scoreField'] ?? null;

                $criteria->addQuery(new ScoreQuery($parsedQuery, $score, $scoreField));
            }
        }

        if (isset($payload['term'])) {
            $term = trim((string) $payload['term']);
            $criteria->setTerm($term);
        }

        if (isset($payload['sort'])) {
            $this->addSorting($payload['sort'], $criteria, $definition, $searchException);
        }

        if (isset($payload['aggregations'])) {
            $this->aggregationParser->buildAggregations($definition, $payload, $criteria, $searchException);
        }

        if (isset($payload['associations'])) {
            foreach ($payload['associations'] as $propertyName => $association) {
                if (!\is_array($association)) {
                    continue;
                }

                if (!\is_string($propertyName)) {
                    throw FrameworkException::associationNotFound((string) $propertyName);
                }

                $field = $definition->getFields()->get($propertyName);

                if (!$field instanceof AssociationField) {
                    throw FrameworkException::associationNotFound($propertyName);
                }

                try {
                    EntityDefinitionQueryHelper::validateFieldIsApiAware($field, $propertyName, $context);
                } catch (ApiProtectionException $exception) {
                    // @deprecated tag:v6.8.0 - Always reject non-visible requested associations.
                    if (Feature::isActive('v6.8.0.0')) {
                        throw $exception;
                    }

                    Feature::triggerDeprecationOrThrow('v6.8.0.0', \sprintf(
                        'Requesting the association "%s.%s" is deprecated because it is not available in the current API scope. It is ignored in 6.7 and will be rejected with HTTP 400 and FRAMEWORK__ACCESSOR_NOT_ALLOWED in 6.8. Remove it from the requested associations.',
                        $definition->getEntityName(),
                        $propertyName,
                    ));

                    continue;
                }

                $ref = $field->getReferenceDefinition();
                if ($field instanceof ManyToManyAssociationField) {
                    $ref = $field->getToManyReferenceDefinition();
                }

                $nested = $criteria->getAssociation($propertyName);

                $this->parse($association, $nested, $ref, $context, null);

                if ($field instanceof TranslationsAssociationField) {
                    $nested->setLimit(null);
                }
            }
        }

        if (isset($payload['fields'])) {
            $fields = [];
            foreach ($payload['fields'] as $accessor) {
                try {
                    EntityDefinitionQueryHelper::validateFieldsAccessorIsApiAware($definition, (string) $accessor, $context);
                } catch (ApiProtectionException $exception) {
                    // @deprecated tag:v6.8.0 - Always reject fields traversing non-visible associations.
                    if (Feature::isActive('v6.8.0.0')) {
                        throw $exception;
                    }

                    Feature::triggerDeprecationOrThrow('v6.8.0.0', \sprintf(
                        'Requesting the field "%s.%s" is deprecated because it traverses an association that is not available in the current API scope. It is ignored in 6.7 and will be rejected with HTTP 400 and FRAMEWORK__ACCESSOR_NOT_ALLOWED in 6.8. Remove it from the requested fields.',
                        $definition->getEntityName(),
                        $accessor,
                    ));

                    continue;
                }

                $fields[] = $accessor;
            }

            $criteria->addFields($fields);
        }

        $searchException->tryToThrow();

        $this->validator->validate($definition->getEntityName(), $criteria, $context);

        return $criteria;
    }

    /**
     * @param list<array{order: string, type: string, field?: string}> $sorting
     *
     * @return list<FieldSorting>
     */
    private function parseSorting(EntityDefinition $definition, array $sorting): array
    {
        $sortings = [];
        foreach ($sorting as $i => $sort) {
            if (!\is_array($sort) || !\is_string($sort['field'] ?? null)) {
                throw DataAbstractionLayerException::invalidSortQuery('The "sort" array needs to be an associative array at least containing a field name', '/sort/' . $i);
            }

            $order = $sort['order'] ?? 'asc';
            $naturalSorting = $sort['naturalSorting'] ?? false;
            $type = $sort['type'] ?? '';

            if (strcasecmp((string) $order, 'desc') === 0) {
                $order = FieldSorting::DESCENDING;
            } else {
                $order = FieldSorting::ASCENDING;
            }

            $class = strcasecmp((string) $type, 'count') === 0 ? CountSorting::class : FieldSorting::class;

            $sortings[] = new $class(
                $this->buildFieldName($definition, $sort['field']),
                $order,
                (bool) $naturalSorting
            );
        }

        return $sortings;
    }

    /**
     * @return list<FieldSorting>
     */
    private function parseSimpleSorting(EntityDefinition $definition, string $query): array
    {
        $parts = array_filter(explode(',', $query));

        if ($parts === []) {
            throw DataAbstractionLayerException::invalidSortQuery('The "sort" parameter needs to be a sorting array or a comma separated list of fields', '/sort');
        }

        $sorting = [];
        foreach ($parts as $part) {
            $first = mb_substr($part, 0, 1);

            $direction = $first === '-' ? FieldSorting::DESCENDING : FieldSorting::ASCENDING;

            if ($direction === FieldSorting::DESCENDING) {
                $part = mb_substr($part, 1);
            }

            $sorting[] = new FieldSorting($this->buildFieldName($definition, $part), $direction);
        }

        return $sorting;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function parseSimpleFilter(
        EntityDefinition $definition,
        array $filters,
        SearchRequestException $searchRequestException,
        string $path,
    ): MultiFilter {
        $queries = [];

        $index = -1;
        foreach ($filters as $field => $value) {
            ++$index;

            if ($field === '') {
                $pointer = '/' . $path . '/' . $index;

                $searchRequestException->add(
                    DataAbstractionLayerException::invalidFilterQuery(\sprintf('The key for %s at position "%d" must not be blank.', $path, $index), $pointer),
                    $pointer
                );

                continue;
            }

            $pointer = '/' . $path . '/' . $field;

            if ($value === '') {
                $searchRequestException->add(
                    DataAbstractionLayerException::invalidFilterQuery(\sprintf('The value for %s "%s" must not be blank.', $path, $field), $pointer),
                    $pointer
                );

                continue;
            }

            if (!\is_scalar($value)) {
                $searchRequestException->add(
                    DataAbstractionLayerException::invalidFilterQuery(\sprintf('The value for %s "%s" must be scalar.', $path, $field), $pointer),
                    $pointer
                );

                continue;
            }

            $queries[] = new EqualsFilter($this->buildFieldName($definition, $field), $value);
        }

        return new MultiFilter(MultiFilter::CONNECTION_AND, $queries);
    }

    /**
     * @param int|numeric-string $page
     */
    private function setPage(mixed $page, Criteria $criteria, SearchRequestException $searchRequestException): void
    {
        if ($page === '') {
            $searchRequestException->add(new InvalidPageQueryException('(empty)'), '/page');

            return;
        }

        if (!is_numeric($page)) {
            $searchRequestException->add(new InvalidPageQueryException($page), '/page');

            return;
        }

        $page = (int) $page;
        if ($page <= 0) {
            $searchRequestException->add(new InvalidPageQueryException($page), '/page');

            return;
        }

        $limit = $criteria->getLimit() ?? 0;

        $offset = $limit * ($page - 1);
        // An integer overflow turns the result into a float, see https://www.php.net/manual/en/language.types.integer.php#language.types.integer.overflow
        // @phpstan-ignore function.alreadyNarrowedType
        if (!\is_int($offset)) {
            $searchRequestException->add(new InvalidPageQueryException($page), '/page');

            return;
        }

        $criteria->setOffset($offset);
    }

    /**
     * @param int|numeric-string $limit
     */
    private function addLimit(mixed $limit, Criteria $criteria, SearchRequestException $searchRequestException, ?int $maxLimit): void
    {
        if ($limit === '') {
            $searchRequestException->add(new InvalidLimitQueryException('(empty)'), '/limit');

            return;
        }

        if (!is_numeric($limit)) {
            $searchRequestException->add(new InvalidLimitQueryException($limit), '/limit');

            return;
        }

        $limit = (int) $limit;
        if ($limit <= 0) {
            $searchRequestException->add(new InvalidLimitQueryException($limit), '/limit');

            return;
        }

        if ($maxLimit !== null && $maxLimit > 0 && $limit > $maxLimit) {
            $searchRequestException->add(new QueryLimitExceededException($this->maxLimit, $limit), '/limit');

            return;
        }

        $criteria->setLimit($limit);
    }

    /**
     * @param array<array<string, mixed>> $filter
     */
    private function addFilter(EntityDefinition $definition, mixed $filter, Criteria $criteria, SearchRequestException $searchException): void
    {
        if (!\is_array($filter)) {
            $searchException->add(DataAbstractionLayerException::invalidFilterQuery('The filter parameter has to be a list of filters.', '/filter'), '/filter');

            return;
        }

        if (array_is_list($filter)) {
            foreach ($filter as $index => $query) {
                if (!\is_array($query)) {
                    $searchException->add(DataAbstractionLayerException::invalidFilterQuery('The filter parameter has to be an array.', '/filter/' . $index), '/filter/' . $index);

                    continue;
                }

                try {
                    $filter = QueryStringParser::fromArray($definition, $query, $searchException, '/filter/' . $index);
                    $criteria->addFilter($filter);
                } catch (DataAbstractionLayerException $ex) {
                    $searchException->add($ex, $ex->getParameters()['path']);
                }
            }

            return;
        }

        $criteria->addFilter($this->parseSimpleFilter($definition, $filter, $searchException, 'filter'));
    }

    /**
     * @param array<array<string, mixed>> $postFilter
     */
    private function addPostFilter(EntityDefinition $definition, mixed $postFilter, Criteria $criteria, SearchRequestException $searchException): void
    {
        if (!\is_array($postFilter)) {
            $searchException->add(DataAbstractionLayerException::invalidFilterQuery('The post-filter parameter has to be a list of filters.', '/post-filter'), '/post-filter');

            return;
        }

        if (array_is_list($postFilter)) {
            foreach ($postFilter as $index => $query) {
                if (!\is_array($query)) {
                    $searchException->add(DataAbstractionLayerException::invalidFilterQuery('The post-filter parameter has to be an array.', '/post-filter/' . $index), '/post-filter/' . $index);

                    continue;
                }

                try {
                    $filter = QueryStringParser::fromArray($definition, $query, $searchException, '/post-filter/' . $index);
                    $criteria->addPostFilter($filter);
                } catch (DataAbstractionLayerException $ex) {
                    $searchException->add($ex, $ex->getParameters()['path']);
                }
            }

            return;
        }

        $criteria->addPostFilter($this->parseSimpleFilter($definition, $postFilter, $searchException, 'post-filter'));
    }

    /**
     * @param list<array{order: string, type: string, field: string}>|string $sort
     */
    private function addSorting(mixed $sort, Criteria $criteria, EntityDefinition $definition, SearchRequestException $searchException): void
    {
        if (!\is_array($sort) && !\is_string($sort)) {
            $searchException->add(DataAbstractionLayerException::invalidSortQuery('The "sort" parameter needs to be a sorting array or a comma separated list of fields', '/sort'), '/sort');

            return;
        }

        try {
            if (\is_array($sort)) {
                $sorting = $this->parseSorting($definition, $sort);
                $criteria->addSorting(...$sorting);

                return;
            }

            $sorting = $this->parseSimpleSorting($definition, $sort);
            $criteria->addSorting(...$sorting);
        } catch (InvalidSortQueryException $ex) {
            $searchException->add($ex, $ex->getParameters()['path']);
        }
    }

    private function buildFieldName(EntityDefinition $definition, string $fieldName): string
    {
        if ($fieldName === Criteria::SCORE_FIELD) {
            // Do not prefix _score fields because they are not actual entity properties but a calculated field in the
            // SQL selection.
            return $fieldName;
        }

        $prefix = $definition->getEntityName() . '.';
        $fieldName = AssociationIdPathNormalizer::normalize($definition, $fieldName);

        if (!str_contains($fieldName, $prefix)) {
            return $prefix . $fieldName;
        }

        return $fieldName;
    }
}
