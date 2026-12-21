---
title: Reindex instead of aborting when an analyzer is missing from the live index
issue: #18117
---
# Core
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to schedule a reindex of the entity when `putMapping` fails with `has not been configured in mappings`, so `system:update:finish` no longer aborts when a mapping references an analyzer the live index does not define.
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to also schedule a reindex when `putMapping` fails with `conflicts with existing mapper` or `cannot change object mapping from`, as on 6.7.
