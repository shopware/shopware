<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\CodeCoverageIgnoreEvaluation;

class InlineIgnoreClass
{
    public function line(int $age): string
    {
        // @codeCoverageIgnore
        $text = (string) $age;

        return $text;
    }

    public function closure(): \Closure
    {
        return static function (int $age): int {
            /* @codeCoverageIgnoreStart */
            $next = $age + 1;
            /* @codeCoverageIgnoreEnd */

            return $next;
        };
    }

    public function prose(int $age): int
    {
        // The @codeCoverageIgnoreStart annotation is not used here.
        return $age;
    }
}

function inlineIgnoreFunction(int $age): int
{
    # @codeCoverageIgnoreStart
    $next = $age + 1;
    # @codeCoverageIgnoreEnd

    return $next;
}
