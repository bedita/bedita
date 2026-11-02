<?php
declare(strict_types=1);

/**
 * BEdita, API-first content management framework
 * Copyright 2016 ChannelWeb Srl, Chialab Srl
 *
 * This file is part of BEdita: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See LICENSE.LGPL or <http://gnu.org/licenses/lgpl-3.0.html> for more details.
 */
namespace BEdita\Core\Model\Action;

use BEdita\Core\Database\Connection;
use BEdita\Core\Exception\InvalidDataException;
use Cake\Collection\CollectionInterface;
use Cake\Database\Expression\QueryExpression;
use Cake\Database\ExpressionInterface;
use Cake\Datasource\EntityInterface;
use Cake\Datasource\Exception\InvalidPrimaryKeyException;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\Association;
use Cake\ORM\Association\BelongsTo;
use Cake\ORM\Association\BelongsToMany;
use Cake\ORM\Association\HasMany;
use Cake\ORM\Association\HasOne;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Utility\Hash;
use Cake\Utility\Inflector;
use InvalidArgumentException;
use LogicException;

/**
 * Command to list entities associated to another entity.
 *
 * @since 4.0.0
 */
class ListAssociatedAction extends BaseAction
{
    /**
     * Name of inverse association.
     *
     * @var string
     */
    public const INVERSE_ASSOCIATION_NAME = '_InverseAssociation';

    /**
     * Association.
     *
     * @var \Cake\ORM\Association
     */
    protected Association $Association;

    /**
     * Action used for listing entities.
     *
     * @var \BEdita\Core\Model\Action\BaseAction
     */
    protected BaseAction $ListAction;

    /**
     * @inheritDoc
     */
    protected function initialize(array $config): void
    {
        $this->Association = $this->getConfig('association');

        $table = $this->Association->getTarget();
        $this->ListAction = new ListEntitiesAction(compact('table'));
    }

    /**
     * Build conditions for primary key.
     *
     * @param \Cake\ORM\Table $table Table object.
     * @param mixed $primaryKey Primary key.
     * @return array
     * @throws \Cake\Datasource\Exception\InvalidPrimaryKeyException Throws an exception if primary key is invalid.
     */
    protected function primaryKeyConditions(Table $table, mixed $primaryKey): array
    {
        $primaryKeyFields = array_map([$table, 'aliasField'], (array)$table->getPrimaryKey());

        $primaryKey = (array)$primaryKey;
        if (count($primaryKeyFields) !== count($primaryKey)) {
            $primaryKey = $primaryKey ?: [null];
            $primaryKey = array_map(function ($key) {
                return var_export($key, true);
            }, $primaryKey);

            throw new InvalidPrimaryKeyException(__(
                'Record not found in table "{0}" with primary key [{1}]',
                $table->getTable(),
                implode(', ', $primaryKey),
            ));
        }

        return array_combine($primaryKeyFields, $primaryKey);
    }

    /**
     * Check that the entity for which associated entities should be listed actually exists.
     *
     * @param array $data Data.
     * @return void
     * @throws \InvalidArgumentException Throws an exception if required option `primaryKey` is missing.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException Throws an exception if the record could not be found.
     */
    protected function checkEntityExists(array $data): void
    {
        if (empty($data['primaryKey'])) {
            throw new InvalidArgumentException(__d('bedita', 'Missing required option "{0}"', 'primaryKey'));
        }

        $source = $this->Association->getSource();
        $conditions = $this->primaryKeyConditions($source, $data['primaryKey']);

        Connection::withPrimaryFallback(function () use ($source, $conditions): void {
            $existing = $source->find()
                ->useReadRole()
                ->where($conditions)
                ->count();
            if (!$existing) {
                throw new RecordNotFoundException(__('Record not found in table "{0}"', $source->getTable()));
            }
        });
    }

    /**
     * Build inverse association for joining.
     *
     * @return \Cake\ORM\Association
     * @throws \LogicException Throws an exception if an Association of an unknown type is passed.
     */
    protected function buildInverseAssociation(): Association
    {
        $this->clearInverseAssociation();
        $sourceTable = $this->Association->getTarget();
        $targetTable = TableRegistry::getTableLocator()->get(static::INVERSE_ASSOCIATION_NAME, [
            'className' => $this->Association->getSource()->getRegistryAlias(),
        ]);
        $targetTable->setTable($this->Association->getSource()->getTable());
        $propertyName = Inflector::underscore(static::INVERSE_ASSOCIATION_NAME);

        $options = compact('propertyName', 'sourceTable', 'targetTable');
        if ($this->Association instanceof HasOne || $this->Association instanceof HasMany) {
            $options += [
                'foreignKey' => $this->Association->getForeignKey(),
                'bindingKey' => $this->Association->getBindingKey(),
            ];

            $association = new BelongsTo(static::INVERSE_ASSOCIATION_NAME, $options);
        } elseif ($this->Association instanceof BelongsTo) {
            $options += [
                'foreignKey' => $this->Association->getForeignKey(),
                'bindingKey' => $this->Association->getBindingKey(),
            ];

            $association = new HasMany(static::INVERSE_ASSOCIATION_NAME, $options);
        } elseif ($this->Association instanceof BelongsToMany) {
            $options += [
                'through' => $this->Association->junction(),
                'foreignKey' => $this->Association->getTargetForeignKey(),
                'targetForeignKey' => $this->Association->getForeignKey(),
                'conditions' => $this->Association->getConditions(),
            ];

            $association = new BelongsToMany(static::INVERSE_ASSOCIATION_NAME, $options);
        } else {
            throw new LogicException(sprintf('Unknown association type "%s"', get_class($this->Association)));
        }

        return $sourceTable->associations()->add($association->getName(), $association);
    }

    /**
     * Ensure to remove previously defined inverse assoications.
     *
     * @return void
     */
    protected function clearInverseAssociation(): void
    {
        $this->Association->getSource()->associations()->remove(static::INVERSE_ASSOCIATION_NAME);
        $this->Association->getTarget()->associations()->remove(static::INVERSE_ASSOCIATION_NAME);

        if ($this->Association instanceof BelongsToMany) {
            $this->Association->junction()->associations()->remove(static::INVERSE_ASSOCIATION_NAME);
        }
    }

    /**
     * Build the query object.
     *
     * @param mixed $primaryKey Primary key
     * @param array $data Data.
     * @param \Cake\ORM\Association $inverseAssociation Inverse association.
     * @return \Cake\ORM\Query\SelectQuery
     * @throws \LogicException Throws an exception if the result of the inner invoked action is not a Query object.
     */
    protected function buildQuery(mixed $primaryKey, array $data, Association $inverseAssociation): SelectQuery
    {
        $joinData = !empty($data['joinData']);
        $list = !empty($data['list']);
        $only = (array)Hash::get($data, 'only', []);
        unset($data['joinData'], $data['list'], $data['only']);

        $table = $this->Association->getTarget();
        $query = $this->ListAction->execute($data);
        if (!($query instanceof SelectQuery)) {
            $type = is_object($query) ? get_class($query) : gettype($query);

            throw new LogicException(sprintf('Instance of "%s" expected, got "%s"', SelectQuery::class, $type));
        }

        if ($list) {
            $primaryKeyFields = array_map([$table, 'aliasField'], (array)$table->getPrimaryKey());
            $query = $query->select($primaryKeyFields);
        }
        if (!empty($only)) {
            $query = $query->where(function (QueryExpression $exp) use ($table, $only) {
                return $exp->in($table->aliasField($table->getPrimaryKey()), $only);
            });
        }
        if ($this->Association instanceof BelongsToMany && $joinData) {
            $query = $query->select($this->Association->junction());
        }
        if (!empty($data['sort'])) {
            $field = (string)Hash::get($data, 'sort.field');
            $direction = strtoupper((string)Hash::get($data, 'sort.direction'));
            // `field` ends up unquoted in ORDER BY: allow only real columns of target table
            if (!$table->hasField($field) || !in_array($direction, ['ASC', 'DESC'], true)) {
                throw new InvalidDataException(sprintf('Invalid sort: "%s" "%s"', $field, $direction));
            }
            $query = $query->orderBy([$table->aliasField($field) => $direction]);
        } elseif ($this->Association instanceof BelongsToMany || $this->Association instanceof HasMany) {
            $sort = $this->sort($this->Association, $primaryKey);
            $query = $query->orderBy($sort);
        }

        $primaryKeyConditions = $this->primaryKeyConditions($inverseAssociation->getTarget(), $primaryKey);

        return $query
            ->enableAutoFields(!$list)
            ->find($this->Association->getFinder())
            ->innerJoinWith($inverseAssociation->getName(), function (SelectQuery $query) use ($primaryKeyConditions) {
                return $query->where($primaryKeyConditions);
            })
            ->formatResults(function (CollectionInterface $results) use ($inverseAssociation) {
                return $results->map(function (EntityInterface $entity) use ($inverseAssociation) {
                    if (!($this->Association instanceof BelongsToMany)) {
                        return $entity->setHidden([$inverseAssociation->getProperty()], true);
                    }

                    $joinData = Hash::get($entity, '_matchingData.' . $this->Association->junction()->getAlias());
                    unset($entity['_matchingData']);
                    $entity->setHidden([$inverseAssociation->getProperty()], true);

                    if (!empty($joinData)) {
                        $this->prepareJoinEntity($joinData);
                        $entity->set('_joinData', $joinData);
                    }

                    return $entity;
                });
            });
    }

    /**
     * Prepare `joinData` entity.
     *
     * @param \Cake\Datasource\EntityInterface $joinData Join data entity.
     * @return void
     * @codeCoverageIgnore
     */
    protected function prepareJoinEntity(EntityInterface $joinData): void
    {
    }

    /**
     * {@inheritDoc}
     *
     * @return \Cake\ORM\Query\SelectQuery|\Cake\Datasource\EntityInterface|null
     */
    public function execute(array $data = []): SelectQuery|EntityInterface|null
    {
        $this->checkEntityExists($data);
        $primaryKey = $data['primaryKey'];
        unset($data['primaryKey']);

        $inverseAssociation = $this->buildInverseAssociation();
        $query = $this->buildQuery($primaryKey, $data, $inverseAssociation);

        // remove temporary alias of inverse association from TableRegistry
        TableRegistry::getTableLocator()->remove(static::INVERSE_ASSOCIATION_NAME);

        if ($this->Association instanceof HasOne || $this->Association instanceof BelongsTo) {
            return $query->first();
        }

        return $query;
    }

    /**
     * Get association sort by association and primary key.
     * When association name is "Children", use Folders.getSort($primaryKey).
     *
     * @param \Cake\ORM\Association $association Association
     * @param mixed $primaryKey Primary key
     * @return \Cake\Database\ExpressionInterface|array<string, 'asc' | 'desc'>
     */
    protected function sort(Association $association, mixed $primaryKey): array|ExpressionInterface
    {
        $sort = $association->getSort();
        if ($association->getName() === 'Children') {
            $sort = TableRegistry::getTableLocator()->get('Folders')->getSort($primaryKey);
        }
        if ($sort instanceof ExpressionInterface) {
            return $sort;
        }

        return (array)$sort;
    }
}
