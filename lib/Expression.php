<?php

namespace educalliance\umvc;

/**
 * A raw SQL fragment to be inserted into a Query without any quoting or checking.
 *
 * This is the only way to pass raw SQL to the {@see Query} builder when the connection is in strict expression mode
 * (see {@see Connection::$strictExpressions}). In non-strict (legacy) mode, plain strings beginning with `(` or `'`
 * are still accepted as raw SQL as well.
 *
 * **Never** create an Expression from user input. Use bound parameters (`:name`) for values instead.
 *
 * Example:
 * ```php
 * $query->andWhere(['<=', new Expression('(course.duration_value)*(duration.num_days)'), ':days'], ['days' => $days]);
 * ```
 */
final class Expression
{
    /**
     * @param string $sql -- the raw SQL fragment
     */
    public function __construct(public readonly string $sql)
    {
    }

    public function __toString(): string
    {
        return $this->sql;
    }
}
