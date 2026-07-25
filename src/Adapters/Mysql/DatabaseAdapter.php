<?php

declare(strict_types=1);

namespace Goletter\Casbin\Adapters\Mysql;

use Psr\Container\ContainerInterface;
use Hyperf\Database\Schema\Schema;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\DbConnection\Db;
use Psr\EventDispatcher\EventDispatcherInterface;
use Casbin\Persist\Adapter;
use Casbin\Persist\BatchAdapter;
use Casbin\Persist\UpdatableAdapter;
use Casbin\Persist\FilteredAdapter;
use Casbin\Persist\Adapters\Filter;
use Casbin\Model\Model;
use Casbin\Persist\AdapterHelper;
use Casbin\Exceptions\InvalidFilterTypeException;
use Goletter\Casbin\Event\PolicyChanged;
use InvalidArgumentException;
use Throwable;
use function Hyperf\Support\make;

/**
 * DatabaseAdapter.
 */
class DatabaseAdapter implements Adapter, BatchAdapter, UpdatableAdapter, FilteredAdapter
{

    use AdapterHelper;

    private const POLICY_FIELD_COUNT = 6;

    private bool $filtered = false;

    /**
     * Rules eloquent model.
     */
    protected Rule $eloquent;

    /**
     * Db
     */
    protected Db $db;

    /**
     * Db
     */
    protected EventDispatcherInterface $eventDispatcher;

    /**
     * tableName
     */
    protected string $tableName;

    /**
     * the DatabaseAdapter constructor.
     */
    public function __construct(ContainerInterface $container, string $tableName)
    {
        $this->tableName = $tableName;
        $this->eloquent = make(Rule::class, ['attributes' => [], 'table' => $this->tableName]);
        $this->db = $container->get(Db::class);
        $this->eventDispatcher = $container->get(EventDispatcherInterface::class);
        $this->initTable();
    }

    public function initTable(): void
    {
        if (!Schema::hasTable($this->tableName)) {
            Schema::create($this->tableName, function (Blueprint $table) {
                $table->increments('id');
                $table->string('ptype')->nullable();
                $table->string('v0')->nullable();
                $table->string('v1')->nullable();
                $table->string('v2')->nullable();
                $table->string('v3')->nullable();
                $table->string('v4')->nullable();
                $table->string('v5')->nullable();
            });
        }
    }

    /**
     * savePolicyLine function.
     *
     * @param string $ptype
     * @param array  $rule
     */
    public function savePolicyLine(string $ptype, array $rule): array
    {
        return $this->buildPolicyLine($ptype, $rule);
    }

    /**
     * loads all policy rules from the storage.
     *
     * @param Model $model
     */
    public function loadPolicy(Model $model): void
    {
        $rows = $this->eloquent->select('ptype', 'v0', 'v1', 'v2', 'v3', 'v4', 'v5')->get()->toArray();

        foreach ($rows as $row) {
            $this->loadPolicyLine($this->formatPolicyLine($row), $model);
        }
    }

    /**
     * saves all policy rules to the storage.
     *
     * @param Model $model
     */
    public function savePolicy(Model $model): void
    {
        $rows = [];
        foreach (['p', 'g'] as $sec) {
            foreach ($model[$sec] as $ptype => $ast) {
                foreach ($ast->policy as $rule) {
                    $rows[] = $this->buildPolicyLine($ptype, $rule);
                }
            }
        }

        $this->db->beginTransaction();
        try {
            $this->eloquent->newQuery()->delete();
            if ($rows !== []) {
                $this->eloquent->insert($rows);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * adds a policy rule to the storage.
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param array  $rule
     */
    public function addPolicy(string $sec, string $ptype, array $rule): void
    {
        $this->eloquent->create($this->buildPolicyLine($ptype, $rule));
        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * Adds a policy rules to the storage.
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param string[][] $rules
     */
    public function addPolicies(string $sec, string $ptype, array $rules): void
    {
        if ($rules === []) {
            return;
        }

        $this->insertPolicyLines($ptype, $rules);
        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param array  $rule
     */
    public function removePolicy(string $sec, string $ptype, array $rule): void
    {
        $this->deletePolicyLine($ptype, $rule);
        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * Removes policy rules from the storage.
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param string[][] $rules
     */
    public function removePolicies(string $sec, string $ptype, array $rules): void
    {
        $this->db->beginTransaction();
        try {
            foreach ($rules as $rule) {
                $this->deletePolicyLine($ptype, $rule);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * RemoveFilteredPolicy removes policy rules that match the filter from the storage.
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param int    $fieldIndex
     * @param string ...$fieldValues
     */
    public function removeFilteredPolicy(string $sec, string $ptype, int $fieldIndex, string ...$fieldValues): void
    {
        $this->buildFilteredQuery($ptype, $fieldIndex, $fieldValues)->delete();
        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * Updates a policy rule from storage.
     * This is part of the Auto-Save feature.
     *
     * @param string $sec
     * @param string $ptype
     * @param string[] $oldRule
     * @param string[] $newPolicy
     */
    public function updatePolicy(string $sec, string $ptype, array $oldRule, array $newPolicy): void
    {
        $this->updatePolicyLine($ptype, $oldRule, $newPolicy);
        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * UpdatePolicies updates some policy rules to storage, like db, redis.
     *
     * @param string $sec
     * @param string $ptype
     * @param string[][] $oldRules
     * @param string[][] $newRules
     * @return void
     */
    public function updatePolicies(string $sec, string $ptype, array $oldRules, array $newRules): void
    {
        if (count($oldRules) !== count($newRules)) {
            throw new InvalidArgumentException('oldRules and newRules must contain the same number of policies.');
        }

        $this->db->beginTransaction();
        try {
            foreach ($oldRules as $i => $oldRule) {
                $this->updatePolicyLine($ptype, $oldRule, $newRules[$i]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));
    }

    /**
     * UpdateFilteredPolicies deletes old rules and adds new rules.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $newPolicies
     * @param integer $fieldIndex
     * @param string ...$fieldValues
     * @return array
     */
    public function updateFilteredPolicies(string $sec, string $ptype, array $newPolicies, int $fieldIndex, string ...$fieldValues): array
    {
        $oldRules = [];

        $this->db->beginTransaction();
        try {
            $rows = $this->buildFilteredQuery($ptype, $fieldIndex, $fieldValues)
                ->select('v0', 'v1', 'v2', 'v3', 'v4', 'v5')
                ->get()
                ->toArray();
            foreach ($rows as $row) {
                $oldRules[] = $this->rowToRule($row);
            }

            $this->buildFilteredQuery($ptype, $fieldIndex, $fieldValues)->delete();
            if ($newPolicies !== []) {
                $this->insertPolicyLines($ptype, $newPolicies);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $this->eventDispatcher->dispatch(new PolicyChanged(__METHOD__, func_get_args()));

        return $oldRules;
    }

    /**
     * Loads only policy rules that match the filter.
     *
     * @param Model $model
     * @param mixed $filter
     */
    public function loadFilteredPolicy(Model $model, $filter): void
    {
        $query = $this->eloquent->newQuery();

        if (is_string($filter)) {
            $query->whereRaw($filter);
        } elseif ($filter instanceof Filter) {
            foreach ($filter->p as $k => $v) {
                $query->where($v, $filter->g[$k]);
            }
        } elseif ($filter instanceof \Closure) {
            $query->where($filter);
        } else {
            throw new InvalidFilterTypeException('invalid filter type');
        }
        $rows = $query->get()->makeHidden(['id'])->toArray();
        foreach ($rows as $row) {
            $this->loadPolicyLine($this->formatPolicyLine($row), $model);
        }
        $this->setFiltered(true);
    }

    /**
     * Returns true if the loaded policy has been filtered.
     *
     * @return bool
     */
    public function isFiltered(): bool
    {
        return $this->filtered;
    }

    /**
     * Sets filtered parameter.
     *
     * @param bool $filtered
     */
    public function setFiltered(bool $filtered): void
    {
        $this->filtered = $filtered;
    }

    private function buildPolicyLine(string $ptype, array $rule): array
    {
        $line = ['ptype' => $ptype];
        for ($i = 0; $i < self::POLICY_FIELD_COUNT; ++$i) {
            $line['v' . $i] = $rule[$i] ?? null;
        }

        return $line;
    }

    private function insertPolicyLines(string $ptype, array $rules): void
    {
        $rows = [];
        foreach ($rules as $rule) {
            $rows[] = $this->buildPolicyLine($ptype, $rule);
        }

        $this->eloquent->insert($rows);
    }

    private function buildPolicyQuery(string $ptype, array $rule)
    {
        $query = $this->eloquent->where('ptype', $ptype);
        foreach ($rule as $key => $value) {
            $query->where('v' . (string) $key, $value);
        }

        return $query;
    }

    private function buildFilteredQuery(string $ptype, int $fieldIndex, array $fieldValues)
    {
        $query = $this->eloquent->where('ptype', $ptype);
        foreach (range(0, self::POLICY_FIELD_COUNT - 1) as $idx) {
            if ($fieldIndex <= $idx && $idx < $fieldIndex + count($fieldValues)) {
                $value = $fieldValues[$idx - $fieldIndex];
                if ($value !== '') {
                    $query->where('v' . (string) $idx, $value);
                }
            }
        }

        return $query;
    }

    private function deletePolicyLine(string $ptype, array $rule): void
    {
        $this->buildPolicyQuery($ptype, $rule)->delete();
    }

    private function updatePolicyLine(string $ptype, array $oldRule, array $newPolicy): void
    {
        $this->buildPolicyQuery($ptype, $oldRule)->update($this->buildPolicyLine($ptype, $newPolicy));
    }

    private function formatPolicyLine(array $row): string
    {
        $values = array_filter($row, static function ($value): bool {
            return $value !== null && $value !== '';
        });

        return implode(', ', $values);
    }

    private function rowToRule(array $row): array
    {
        return array_values(array_filter($row, static function ($value): bool {
            return $value !== null && $value !== '';
        }));
    }
}
