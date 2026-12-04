<?php
declare(strict_types=1);

/**
 * BEdita, API-first content management framework
 * Copyright 2024 ChannelWeb Srl, Chialab Srl
 *
 * This file is part of BEdita: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See LICENSE.LGPL or <http://gnu.org/licenses/lgpl-3.0.html> for more details.
 */
namespace BEdita\Core\Test\TestCase\Model\Action;

use BEdita\Core\Exception\InvalidDataException;
use BEdita\Core\Model\Action\ListRelatedObjectsAction;
use BEdita\Core\Model\Action\SetRelatedObjectsAction;
use BEdita\Core\Model\Action\SortRelatedObjectsAction;
use BEdita\Core\Utility\LoggedUser;
use Cake\ORM\Association\BelongsToMany;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * {@see \BEdita\Core\Model\Action\SortRelatedObjectsAction} Test Case
 * {@see \BEdita\Core\Model\Action\SetRelatedObjectsAction} Test Case
 * {@see \BEdita\Core\Model\Action\ListRelatedObjectsAction} Test Case
 */
#[CoversClass(SortRelatedObjectsAction::class)]
#[CoversClass(SetRelatedObjectsAction::class)]
#[CoversClass(ListRelatedObjectsAction::class)]
class SortRelatedObjectsActionTest extends TestCase
{
    /**
     * Fixtures
     *
     * @var array
     */
    protected array $fixtures = [
        'plugin.BEdita/Core.ObjectTypes',
        'plugin.BEdita/Core.PropertyTypes',
        'plugin.BEdita/Core.Properties',
        'plugin.BEdita/Core.Relations',
        'plugin.BEdita/Core.RelationTypes',
        'plugin.BEdita/Core.Objects',
        'plugin.BEdita/Core.ObjectRelations',
        'plugin.BEdita/Core.Profiles',
        'plugin.BEdita/Core.Users',
        'plugin.BEdita/Core.Roles',
        'plugin.BEdita/Core.RolesUsers',
    ];

    /**
     * @inheritDoc
     */
    public function setUp(): void
    {
        parent::setUp();

        LoggedUser::setUserAdmin();
    }

    /**
     * @inheritDoc
     */
    public function tearDown(): void
    {
        parent::tearDown();

        LoggedUser::resetUser();
    }

    /**
     * Test `execute`.
     *
     * @return void
     */
    public function testExecute(): void
    {
        $id = 2;
        $Documents = $this->fetchTable('documents');
        $relationName = 'test';
        $relationKey = 'Test';
        $entity = $Documents->get($id);
        $relatedEntities = $Documents->get($id, contain: [$relationKey])->get($relationName);
        $association = $Documents->getAssociation($relationKey);
        $action = new SortRelatedObjectsAction(compact('association'));
        $action(['entity' => $entity, 'field' => 'title', 'direction' => 'desc']);
        $relatedEntitiesCompare = $Documents->get($id, contain: [$relationKey])->get($relationName);
        static::assertEquals($relatedEntities[0]->get('id'), $relatedEntitiesCompare[1]->get('id'));
        static::assertEquals($relatedEntities[1]->get('id'), $relatedEntitiesCompare[0]->get('id'));
        static::assertEquals(1, $relatedEntitiesCompare[0]->get('_joinData')['priority']);
        static::assertEquals(2, $relatedEntitiesCompare[1]->get('_joinData')['priority']);
        $action(['entity' => $entity, 'field' => 'title', 'direction' => 'asc']);
        $relatedEntitiesCompare = $Documents->get($id, contain: [$relationKey])->get($relationName);
        static::assertEquals($relatedEntities[0]->get('id'), $relatedEntitiesCompare[0]->get('id'));
        static::assertEquals($relatedEntities[1]->get('id'), $relatedEntitiesCompare[1]->get('id'));
        static::assertEquals(1, $relatedEntitiesCompare[0]->get('_joinData')['priority']);
        static::assertEquals(2, $relatedEntitiesCompare[1]->get('_joinData')['priority']);

        // test inverse association
        $id = 4; // gustavo supporto profile
        $Profiles = $this->fetchTable('profiles');
        $relationName = 'inverse_test';
        $relationKey = 'InverseTest';
        $entity = $Profiles->get($id);
        $relatedEntities = $Profiles->get($id, contain: [$relationKey])->get($relationName);
        $association = $Profiles->getAssociation($relationKey);
        $action = new SortRelatedObjectsAction(compact('association'));
        $action(['entity' => $entity, 'field' => 'title', 'direction' => 'asc']);
        $relatedEntitiesCompare = $Profiles->get($id, contain: [$relationKey])->get($relationName);
        static::assertEquals($relatedEntities[0]->get('id'), $relatedEntitiesCompare[1]->get('id'));
        static::assertEquals($relatedEntities[1]->get('id'), $relatedEntitiesCompare[0]->get('id'));
        static::assertEquals(1, $relatedEntitiesCompare[0]->get('_joinData')['inv_priority']);
        static::assertEquals(2, $relatedEntitiesCompare[1]->get('_joinData')['inv_priority']);
        $action(['entity' => $entity, 'field' => 'title', 'direction' => 'desc']);
        $relatedEntitiesCompare = $Profiles->get($id, contain: [$relationKey])->get($relationName);
        static::assertEquals($relatedEntities[0]->get('id'), $relatedEntitiesCompare[0]->get('id'));
        static::assertEquals($relatedEntities[1]->get('id'), $relatedEntitiesCompare[1]->get('id'));
        static::assertEquals(1, $relatedEntitiesCompare[0]->get('_joinData')['inv_priority']);
        static::assertEquals(2, $relatedEntitiesCompare[1]->get('_joinData')['inv_priority']);
    }

    /**
     * Data provider for `testExecuteInvalidSort`.
     *
     * @return array
     */
    public static function executeInvalidSortProvider(): array
    {
        return [
            'subquery in field' => [
                "(CASE WHEN (SELECT COUNT(*) FROM users WHERE username = 'first user') > 0 THEN Objects.id ELSE 1000000 - Objects.id END)",
                'ASC',
            ],
            'expression in field' => ['id * 1', 'ASC'],
            'aliased field' => ['Objects.title', 'ASC'],
            'unknown field' => ['not_a_column', 'ASC'],
            'invalid direction' => ['title', 'ASC, id'],
        ];
    }

    /**
     * Test `execute` rejects sort field/direction that are not a column / ASC|DESC (SQL injection in ORDER BY).
     *
     * @param string $field Sort field
     * @param string $direction Sort direction
     * @return void
     */
    #[DataProvider('executeInvalidSortProvider')]
    public function testExecuteInvalidSort(string $field, string $direction): void
    {
        $this->expectException(InvalidDataException::class);
        $Documents = $this->fetchTable('documents');
        $entity = $Documents->get(2);
        $association = $Documents->getAssociation('Test');
        $action = new SortRelatedObjectsAction(compact('association'));
        $action(compact('entity', 'field', 'direction'));
    }

    /**
     * Test `execute` with invalid association.
     *
     * @return void
     */
    public function testExecuteInvalidAssociation(): void
    {
        $expectedException = new InvalidDataException('Invalid association: test');
        $this->expectExceptionObject($expectedException);
        $association = new BelongsToMany('test');
        $action = new SortRelatedObjectsAction(compact('association'));
        $action(['entity' => null, 'field' => 'title', 'direction' => 'desc']);
    }

    /**
     * Test `execute` with missing required field.
     *
     * @return void
     */
    public function testExecuteMissingRequiredField(): void
    {
        $expectedException = new InvalidDataException('Missing required key "direction"');
        $this->expectExceptionObject($expectedException);
        $id = 2;
        $Documents = $this->fetchTable('documents');
        $entity = $Documents->get($id);
        $association = $Documents->getAssociation('Test');
        $action = new SortRelatedObjectsAction(compact('association'));
        $action(['entity' => $entity, 'field' => 'title']);
    }
}
