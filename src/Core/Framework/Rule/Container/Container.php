<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Rule\Container;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\UnknownConditionRule;
use Shopware\Core\Framework\Validation\Constraint\ArrayOfType;

/**
 * AbstractContainer implements setRules and addRule of the container interface
 */
#[Package('fundamentals@after-sales')]
abstract class Container extends Rule implements ContainerInterface
{
    /**
     * @var list<Rule>
     */
    protected array $rules = [];

    /**
     * Constructor params will be used for internal rules
     *
     * new ConcreteContainer(
     *      new TrueRule,
     *      new FalseRule,
     * )
     *
     * @param list<Rule> $rules
     */
    public function __construct(array $rules = [])
    {
        parent::__construct();
        foreach ($rules as $rule) {
            $this->addRule($rule);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $key => $value) {
            // Serialized keys are "\0Class\0name" for private and "\0*\0name" for protected properties
            $parts = explode("\0", (string) $key);
            $name = array_pop($parts);
            if (isset($parts[1]) && $parts[1] !== '*') {
                /** @var class-string $scope */
                $scope = $parts[1];
            } else {
                $scope = property_exists($this, $name) ? (new \ReflectionProperty($this, $name))->class : static::class;
            }

            \Closure::bind(function () use ($name, $value): void {
                // @phpstan-ignore property.dynamicName (the property name comes from the serialized key)
                $this->$name = $value;
            }, $this, $scope)();
        }

        foreach ($this->rules as $i => $rule) {
            if ($rule instanceof \__PHP_Incomplete_Class) {
                $this->rules[$i] = new UnknownConditionRule();
            }
        }

        // @deprecated tag:v6.8.0 - Remove the compatibility call to subclass __wakeup hooks.
        if (!Feature::isActive('v6.8.0.0') && method_exists($this, '__wakeup')) {
            $this->__wakeup();
        }
    }

    /**
     * @param list<Rule> $rules
     */
    public function setRules(array $rules): void
    {
        $this->rules = $rules;
    }

    public function addRule(Rule $rule): void
    {
        $this->rules[] = $rule;
    }

    /**
     * @return list<Rule>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function getConstraints(): array
    {
        return [
            'rules' => [new ArrayOfType(Rule::class)],
        ];
    }
}
