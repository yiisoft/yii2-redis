<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use yii\base\BaseObject;
use yii\base\InvalidParamException;
use yii\base\NotSupportedException;
use yii\db\Exception;
use yii\db\Expression;

/**
 * LuaScriptBuilder builds lua scripts used for retrieving data from redis.
 *
 * @author Carsten Brandt <mail@cebe.cc>
 * @since 2.0
 */
class LuaScriptBuilder extends BaseObject
{
    /**
     * Builds a Lua script for finding a list of records
     * @param ActiveQuery $query the query used to build the script
     * @return string
     */
    public function buildAll(ActiveQuery $query): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=n+1 pks[n]=redis.call('HGETALL',$key .. pk)", 'pks');
    }

    /**
     * Builds a Lua script for finding one record
     * @param ActiveQuery $query the query used to build the script
     * @return string
     */
    public function buildOne(ActiveQuery $query): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "do return redis.call('HGETALL',$key .. pk) end", 'pks');
    }

    /**
     * Builds a Lua script for finding a column
     * @param ActiveQuery $query the query used to build the script
     * @param string $column name of the column
     * @return string
     */
    public function buildColumn(ActiveQuery $query, string $column): string
    {
        // TODO add support for indexBy
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=n+1 pks[n]=redis.call('HGET',$key .. pk," . $this->quoteValue($column) . ')', 'pks');
    }

    /**
     * Builds a Lua script for getting count of records
     * @param ActiveQuery $query the query used to build the script
     * @return string
     */
    public function buildCount(ActiveQuery $query): string
    {
        return $this->build($query, 'n=n+1', 'n');
    }

    /**
     * Builds a Lua script for finding the sum of a column
     * @param ActiveQuery $query the query used to build the script
     * @param string $column name of the column
     * @return string
     */
    public function buildSum(ActiveQuery $query, string $column): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=n+redis.call('HGET',$key .. pk," . $this->quoteValue($column) . ')', 'n');
    }

    /**
     * Builds a Lua script for finding the average of a column
     * @param ActiveQuery $query the query used to build the script
     * @param string $column name of the column
     * @return string
     */
    public function buildAverage(ActiveQuery $query, string $column): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=n+1 if v==nil then v=0 end v=v+redis.call('HGET',$key .. pk," . $this->quoteValue($column) . ')', 'v/n');
    }

    /**
     * Builds a Lua script for finding the min value of a column
     * @param ActiveQuery $query the query used to build the script
     * @param string $column name of the column
     * @return string
     */
    public function buildMin(ActiveQuery $query, string $column): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=redis.call('HGET',$key .. pk," . $this->quoteValue($column) . ') if v==nil or n<v then v=n end', 'v');
    }

    /**
     * Builds a Lua script for finding the max value of a column
     * @param ActiveQuery $query the query used to build the script
     * @param string $column name of the column
     * @return string
     */
    public function buildMax(ActiveQuery $query, string $column): string
    {
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix() . ':a:');

        return $this->build($query, "n=redis.call('HGET',$key .. pk," . $this->quoteValue($column) . ') if v==nil or n>v then v=n end', 'v');
    }

    /**
     * @param ActiveQuery $query the query used to build the script
     * @param string $buildResult the lua script for building the result
     * @param string $return the lua variable that should be returned
     * @throws NotSupportedException when query contains unsupported order by condition
     * @return string
     */
    private function build(ActiveQuery $query, string $buildResult, string $return): string
    {
        $columns = [];
        if ($query->where !== null) {
            $condition = $this->buildCondition($query->where, $columns);
        } else {
            $condition = 'true';
        }

        $start = $query->getOffsetValue();
        $limit = $query->getLimitValue();
        $limitCondition = 'i>' . $start . ($limit === null ? '' : ' and i<=' . ($start + $limit));
        $modelClass = $query->modelClass;
        $key = $this->quoteValue($modelClass::keyPrefix());
        $loadColumnValues = '';
        foreach ($columns as $column => $alias) {
            $loadColumnValues .= "local $alias=redis.call('HGET',$key .. ':a:' .. pk, " . $this->quoteValue($column) . ")\n";
        }

        $getAllPks = <<<EOF
local allpks=redis.call('LRANGE',$key,0,-1)
EOF;
        if (!empty($query->orderBy)) {
            if (count($query->orderBy) > 1) {
                throw new NotSupportedException(
                    'orderBy by multiple columns is not currently supported by redis ActiveRecord.'
                );
            }

            $k = key($query->orderBy);
            $v = $query->orderBy[$k];
            if (is_numeric($k)) {
                $orderColumn = $v;
                $orderType = 'ASC';
            } else {
                $orderColumn = $k;
                $orderType = $v === SORT_DESC ? 'DESC' : 'ASC';
            }

            $getAllPks = $this->buildOrderedPkLookup($key, $orderColumn, $orderType);
        }

        return <<<EOF
$getAllPks
local pks={}
local n=0
local v=nil
local i=0
local key=$key
for k,pk in ipairs(allpks) do
    $loadColumnValues
    if $condition then
      i=i+1
      if $limitCondition then
        $buildResult
      end
    end
end
return $return
EOF;
    }

    /**
     * Builds the Lua that loads primary keys in [[ActiveQuery::orderBy()]] order.
     *
     * `SORT` is a write command, so a read-only replica rejects it and the query used to
     * return an empty list. Redis 7 and newer provide the read-only `SORT_RO`. Any
     * `SORT_RO` error other than a non-numeric score retries with `SORT`. `pcall` catches
     * an ACL denial, so the command does not need a separate permission check. Older
     * replicas, and replicas where `SORT_RO` is denied, sort the key list in Lua with
     * `LRANGE` and `HGET`. An empty score sorts as zero. A non-numeric score, including
     * `NaN`, switches that fallback to alphabetical order. Equal scores are ordered by
     * the key, matching `SORT`.
     *
     * @param string $key quoted key prefix literal
     * @param string $orderColumn attribute used for sorting
     * @param string $orderType `ASC` or `DESC`
     * @return string
     */
    private function buildOrderedPkLookup(string $key, string $orderColumn, string $orderType): string
    {
        $orderColumn = $this->quoteValue($orderColumn);

        return <<<EOF
local column = $orderColumn
local bypattern = $key .. ':a:*->' .. column
local function sort_by(command, alpha)
    if alpha then
        return redis.pcall(command, $key, 'BY', bypattern, '$orderType', 'ALPHA')
    end
    return redis.pcall(command, $key, 'BY', bypattern, '$orderType')
end
local function is_non_numeric(result)
    return result['err'] ~= nil and string.find(result['err'], 'converted into double', 1, true) ~= nil
end
local function sort_keys(alpha)
    local result = sort_by('SORT_RO', alpha)
    if result['err'] ~= nil and not is_non_numeric(result) then
        result = sort_by('SORT', alpha)
    end
    return result
end
local allpks = sort_keys(false)
if is_non_numeric(allpks) then
    allpks = sort_keys(true)
end
if allpks['err'] ~= nil and string.find(allpks['err'], 'READONLY', 1, true) ~= nil then
    local entries = redis.call('LRANGE', $key, 0, -1)
    local rows = {}
    local alpha = false
    for index, pk in ipairs(entries) do
        local score = redis.call('HGET', $key .. ':a:' .. pk, column)
        if score ~= false and score ~= '' then
            local numeric = tonumber(score)
            if numeric == nil or numeric ~= numeric then
                alpha = true
            end
        end
        rows[index] = {pk, score}
    end
    table.sort(rows, function(left, right)
        local leftScore
        local rightScore
        if alpha then
            leftScore = left[2] ~= false and left[2] or ''
            rightScore = right[2] ~= false and right[2] or ''
        else
            leftScore = tonumber(left[2] or '') or 0
            rightScore = tonumber(right[2] or '') or 0
        end
        if leftScore == rightScore then
            leftScore = left[1]
            rightScore = right[1]
        end
        if '$orderType' == 'DESC' then
            return leftScore > rightScore
        end
        return leftScore < rightScore
    end)
    allpks = {}
    for index, row in ipairs(rows) do
        allpks[index] = row[1]
    end
end
EOF;
    }

    /**
     * Adds a column to the list of columns to retrieve and creates an alias
     * @param string $column the column name to add
     * @param array<array-key, string> $columns list of columns given by reference
     * @return string the alias generated for the column name
     */
    private function addColumn(string|int $column, array &$columns): string
    {
        if (isset($columns[$column])) {
            return $columns[$column];
        }
        $name = 'c' . preg_replace('/[^a-z]+/i', '', (string) $column) . count($columns);

        return $columns[$column] = $name;
    }

    /**
     * Quotes a string value for use in a query.
     * Note that if the parameter is not a string or int, it will be returned without change.
     * @param mixed $str value to be quoted
     * @return mixed the properly quoted value
     */
    private function quoteValue(mixed $str): mixed
    {
        if (!is_string($str) && !is_int($str)) {
            return $str;
        }

        return "'" . addcslashes((string) $str, "\000\n\r\\\032\047") . "'";
    }

    /**
     * Parses the condition specification and generates the corresponding Lua expression.
     * @param mixed $condition the condition specification. Please refer to [[ActiveQuery::where()]]
     * on how to specify a condition.
     * @param array<array-key, string> $columns the list of columns and aliases to be used
     * @return string the generated SQL expression
     * @throws \yii\db\Exception if the condition is in bad format
     * @throws \yii\base\NotSupportedException if the condition is not an array
     */
    public function buildCondition(mixed $condition, array &$columns): string
    {
        static $builders = [
            'not' => 'buildNotCondition',
            'and' => 'buildAndCondition',
            'or' => 'buildAndCondition',
            'between' => 'buildBetweenCondition',
            'not between' => 'buildBetweenCondition',
            'in' => 'buildInCondition',
            'not in' => 'buildInCondition',
            'like' => 'buildLikeCondition',
            'not like' => 'buildLikeCondition',
            'or like' => 'buildLikeCondition',
            'or not like' => 'buildLikeCondition',
            '>' => 'buildCompareCondition',
            '>=' => 'buildCompareCondition',
            '<' => 'buildCompareCondition',
            '<=' => 'buildCompareCondition',
        ];

        if (!is_array($condition)) {
            throw new NotSupportedException('Where condition must be an array in redis ActiveRecord.');
        }
        if (isset($condition[0])) { // operator format: operator, operand 1, operand 2, ...
            $operator = strtolower($condition[0]);
            if (isset($builders[$operator])) {
                $method = $builders[$operator];
                array_shift($condition);

                return $this->$method($operator, $condition, $columns);
            }

            throw new Exception('Found unknown operator in query: ' . $operator);
        }

        // hash format: 'column1' => 'value1', 'column2' => 'value2', ...
        return $this->buildHashCondition($condition, $columns);
    }

    /**
     * @param array<mixed> $condition
     * @param array<array-key, string> $columns
     */
    private function buildHashCondition(array $condition, array &$columns): string
    {
        $parts = [];
        foreach ($condition as $column => $value) {
            if (is_array($value)) { // IN condition
                $parts[] = $this->buildInCondition('in', [$column, $value], $columns);
            } else {
                if (is_bool($value)) {
                    $value = (int) $value;
                }
                if ($value === null) {
                    $parts[] = "redis.call('HEXISTS',key .. ':a:' .. pk, " . $this->quoteValue($column) . ')==0';
                } elseif ($value instanceof Expression) {
                    $column = $this->addColumn($column, $columns);
                    $parts[] = "$column==" . $value->expression;
                } else {
                    $column = $this->addColumn($column, $columns);
                    $value = $this->quoteValue($value);
                    $parts[] = "$column==$value";
                }
            }
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(') and (', $parts) . ')';
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $params
     */
    private function buildNotCondition(string $operator, array $operands, array &$params): string
    {
        if (count($operands) != 1) {
            throw new InvalidParamException("Operator '$operator' requires exactly one operand.");
        }

        $operand = reset($operands);
        if (is_array($operand)) {
            $operand = $this->buildCondition($operand, $params);
        }

        return "$operator ($operand)";
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $columns
     */
    private function buildAndCondition(string $operator, array $operands, array &$columns): string
    {
        $parts = [];
        foreach ($operands as $operand) {
            if (is_array($operand)) {
                $operand = $this->buildCondition($operand, $columns);
            }
            if ($operand !== '') {
                $parts[] = $operand;
            }
        }
        if (!empty($parts)) {
            return '(' . implode(") $operator (", $parts) . ')';
        }

        return '';
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $columns
     */
    private function buildBetweenCondition(string $operator, array $operands, array &$columns): string
    {
        if (!isset($operands[0], $operands[1], $operands[2])) {
            throw new Exception("Operator '$operator' requires three operands.");
        }

        list($column, $value1, $value2) = $operands;

        $value1 = $this->quoteValue($value1);
        $value2 = $this->quoteValue($value2);
        $column = $this->addColumn($column, $columns);

        $condition = "$column >= $value1 and $column <= $value2";
        return $operator === 'not between' ? "not ($condition)" : $condition;
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $columns
     */
    private function buildInCondition(string $operator, array $operands, array &$columns): string
    {
        if (!isset($operands[0], $operands[1])) {
            throw new Exception("Operator '$operator' requires two operands.");
        }

        list($column, $values) = $operands;

        $values = (array) $values;

        if (empty($values) || $column === []) {
            return $operator === 'in' ? 'false' : 'true';
        }

        if (is_array($column) && count($column) > 1) {
            return $this->buildCompositeInCondition($operator, $column, $values, $columns);
        }

        if (is_array($column)) {
            $column = reset($column);
        }
        $columnAlias = $this->addColumn($column, $columns);
        $parts = [];
        foreach ($values as $value) {
            if (is_array($value)) {
                $value = isset($value[$column]) ? $value[$column] : null;
            }
            if ($value === null) {
                $parts[] = "redis.call('HEXISTS',key .. ':a:' .. pk, " . $this->quoteValue($column) . ')==0';
            } elseif ($value instanceof Expression) {
                $parts[] = "$columnAlias==" . $value->expression;
            } else {
                $value = $this->quoteValue($value);
                $parts[] = "$columnAlias==$value";
            }
        }
        $operator = $operator === 'in' ? '' : 'not ';

        return "$operator(" . implode(' or ', $parts) . ')';
    }

    /**
     * @param array<array-key, string> $inColumns
     * @param array<mixed> $values
     * @param array<array-key, string> $columns
     */
    protected function buildCompositeInCondition(string $operator, array $inColumns, array $values, array &$columns): string
    {
        $vss = [];
        foreach ($values as $value) {
            $vs = [];
            foreach ($inColumns as $column) {
                if (isset($value[$column])) {
                    $columnAlias = $this->addColumn($column, $columns);
                    $vs[] = "$columnAlias==" . $this->quoteValue($value[$column]);
                } else {
                    $vs[] = "redis.call('HEXISTS',key .. ':a:' .. pk, " . $this->quoteValue($column) . ')==0';
                }
            }
            $vss[] = '(' . implode(' and ', $vs) . ')';
        }
        $operator = $operator === 'in' ? '' : 'not ';

        return "$operator(" . implode(' or ', $vss) . ')';
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $columns
     */
    protected function buildCompareCondition(string $operator, array $operands, array &$columns): string
    {
        if (!isset($operands[0], $operands[1])) {
            throw new Exception("Operator '$operator' requires two operands.");
        }

        list($column, $value) = $operands;

        $column = $this->addColumn($column, $columns);
        if (is_numeric($value)) {
            return "tonumber($column) $operator $value";
        }
        $value = $this->quoteValue($value);
        return "$column $operator $value";
    }

    /**
     * @param array<mixed> $operands
     * @param array<array-key, string> $columns
     */
    private function buildLikeCondition(string $operator, array $operands, array &$columns): never
    {
        throw new NotSupportedException('LIKE conditions are not supported by redis ActiveRecord.');
    }
}
