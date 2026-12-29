<?php
declare(strict_types=1);

/**
 * BEdita, API-first content management framework
 * Copyright 2019 ChannelWeb Srl, Chialab Srl
 *
 * This file is part of BEdita: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See LICENSE.LGPL or <http://gnu.org/licenses/lgpl-3.0.html> for more details.
 */
namespace BEdita\Core\Model\Table;

use ArrayObject;
use BEdita\Core\Exception\BadFilterException;
use BEdita\Core\Exception\ImmutableResourceException;
use BEdita\Core\Model\Entity\AuthProvider;
use BEdita\Core\Model\Enum\ObjectEntityStatus;
use BEdita\Core\Model\Table\ObjectsBaseTable as Table;
use BEdita\Core\Model\Validation\UsersValidator;
use BEdita\Core\Utility\LoggedUser;
use Cake\Core\Configure;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\Event;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\ServerRequest;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table as CakeTable;
use Cake\Utility\Hash;
use Cake\Validation\Validator;

/**
 * Users Model
 *
 * @property \Cake\ORM\Association\HasMany $ExternalAuth
 * @property \Cake\ORM\Association\BelongsToMany $Roles
 * @method \BEdita\Core\Model\Entity\User get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \BEdita\Core\Model\Entity\User newEntity(array $data, array $options = [])
 * @method \BEdita\Core\Model\Entity\User[] newEntities(array $data, array $options = [])
 * @method \BEdita\Core\Model\Entity\User|false save(\Cake\Datasource\EntityInterface $entity, array $options = [])
 * @method \BEdita\Core\Model\Entity\User patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \BEdita\Core\Model\Entity\User[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \BEdita\Core\Model\Entity\User findOrCreate(\Cake\ORM\Query\SelectQuery|callable|array $search, ?callable $callback = null, array $options = [])
 * @method \BEdita\Core\Model\Entity\User newEmptyEntity()
 * @method \BEdita\Core\Model\Entity\User[]|\Cake\Datasource\ResultSetInterface<\BEdita\Core\Model\Entity\User>|false saveMany(iterable $entities, array $options = [])
 * @method \BEdita\Core\Model\Entity\User[]|\Cake\Datasource\ResultSetInterface<\BEdita\Core\Model\Entity\User> saveManyOrFail(iterable $entities, array $options = [])
 * @method \BEdita\Core\Model\Entity\User[]|\Cake\Datasource\ResultSetInterface<\BEdita\Core\Model\Entity\User>|false deleteMany(iterable $entities, array $options = [])
 * @method \BEdita\Core\Model\Entity\User[]|\Cake\Datasource\ResultSetInterface<\BEdita\Core\Model\Entity\User> deleteManyOrFail(iterable $entities, array $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 * @since 4.0.0
 */
class UsersTable extends Table
{
    use LocatorAwareTrait;

    /**
     * Administrator user id
     *
     * @var int
     */
    public const ADMIN_USER = 1;

    /**
     * Deleted user prefix
     *
     * @var string
     */
    public const DELETED_USER_PREFIX = '__deleted-';

    /**
     * @inheritDoc
     */
    protected string $_validatorClass = UsersValidator::class;

    /**
     * {@inheritDoc}
     *
     * @codeCoverageIgnore
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('users');
        $this->setPrimaryKey('id');
        $this->setDisplayField('username');
        $this->getSchema()->setColumnType('user_preferences', 'json');

        $this->extensionOf('Profiles');

        $this->getBehavior('UniqueName')->setConfig([
            'sourceField' => 'username',
            'prefix' => 'user-',
        ]);

        $this->hasMany('ExternalAuth', [
            'foreignKey' => 'user_id',
        ]);

        $this->belongsToMany('Roles', [
            'through' => 'RolesUsers',
        ]);

        $this->setupSimpleSearch([
            'fields' => [
                'username',
                'title',
                'name',
                'surname',
                'email',
                'description',
                'body',
            ],
        ]);

        EventManager::instance()->on('Authentication.afterIdentify', [$this, 'login']);
        EventManager::instance()->on('Authentication.failure', [$this, 'authFailure']);
    }

    /**
     * Signup validation
     *
     * @param \Cake\Validation\Validator $validator The validator
     * @return \Cake\Validation\Validator
     * @codeCoverageIgnore
     */
    public function validationSignup(Validator $validator): Validator
    {
        $validator = $this->validationDefault($validator);

        $validator
            ->remove('email')
            ->email('email')
            ->add('email', 'unique', ['rule' => 'validateUnique', 'provider' => 'table']);

        $validator->requirePresence('password_hash', function () {
            return Configure::read('Signup.requirePassword', true);
        });
        $validator->notEmptyString('password_hash');

        $validator->requirePresence('email', function () {
            return Configure::read('Signup.requireEmail', true);
        });

        return $validator;
    }

    /**
     * External auth signup validation
     *
     * @param \Cake\Validation\Validator $validator The validator
     * @return \Cake\Validation\Validator
     * @codeCoverageIgnore
     */
    public function validationSignupExternal(Validator $validator): Validator
    {
        $validator = $this->validationDefault($validator);

        $validator
            ->remove('email')
            ->email('email')
            ->requirePresence('email')
            ->add('email', 'unique', ['rule' => 'validateUnique', 'provider' => 'table']);

        return $validator;
    }

    /**
     * {@inheritDoc}
     *
     * @codeCoverageIgnore
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['username']));
        $rules->add($rules->isUnique(['email']));

        return $rules;
    }

    /**
     * {@inheritDoc}
     *
     * @codeCoverageIgnore
     */
    public function implementedEvents(): array
    {
        $implementedEvents = parent::implementedEvents();
        $implementedEvents += [
            'Auth.externalAuth' => 'externalAuthLogin',
        ];

        return $implementedEvents;
    }

    /**
     * Update last login.
     *
     * @param \Cake\Event\EventInterface $event Dispatched event.
     * @return void
     */
    public function login(EventInterface $event): void
    {
        /** @var \Authentication\IdentityInterface|null $identity */
        $identity = Hash::get((array)$event->getData(), 'identity');
        if (empty($identity) || empty($identity->getIdentifier())) {
            return;
        }

        /** @var \Cake\ORM\Behavior\TimestampBehavior $timestampBehavior */
        $timestampBehavior = $this->getBehavior('Timestamp');
        $this->updateAll(
            [
                'last_login' => $timestampBehavior->timestamp(),
                'num_login_err' => 0,
            ],
            [
                'id' => $identity->getIdentifier(),
            ],
        );
    }

    /**
     * Update fields on authentication failure.
     *
     * @param \Cake\Event\EventInterface $event Dispatched event.
     * @return void
     */
    public function authFailure(EventInterface $event): void
    {
        /** @var \Cake\Http\ServerRequest|null $request */
        $request = $event->getData('request');
        if (
            !$request instanceof ServerRequest ||
            (string)$request->getData('grant_type') !== 'password'
        ) {
            return;
        }

        /** @var \Cake\ORM\Behavior\TimestampBehavior $timestampBehavior */
        $timestampBehavior = $this->getBehavior('Timestamp');
        $this->updateAll(
            [
                'last_login_err' => $timestampBehavior->timestamp(),
                new QueryExpression('num_login_err = num_login_err + 1'),
            ],
            [
                'username' => (string)$request->getData('username'),
            ],
        );
    }

    /**
     * Create external auth record for this user.
     *
     * @param \Cake\Event\EventInterface $event Dispatched event.
     * @param \Cake\Datasource\EntityInterface $authProvider Auth provider entity.
     * @param string $providerUsername Provider username.
     * @param int $userId Existing user entity id, if null a new user is created.
     * @return void
     */
    public function externalAuthLogin(EventInterface $event, EntityInterface $authProvider, string $providerUsername, ?int $userId = null): void
    {
        $params = $event->getData('params');
        $externalAuth = $this->ExternalAuth->newEntity([
            'auth_provider_id' => $authProvider->id,
            'provider_username' => $providerUsername,
            'params' => $params,
        ]);
        if (!empty($userId)) {
            $externalAuth->set('user_id', $userId);
        }

        $event->setResult($this->ExternalAuth->saveOrFail($externalAuth));
    }

    /**
     * Find users by their external auth providers.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object instance.
     * @param \BEdita\Core\Model\Entity\AuthProvider|array|string|int $auth_provider Auth provider data passed to `\BEdita\Core\Model\Table\ExternalAuthTable::findAuthProvider()`.
     * @param array|string|null $username Provider username.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findExternalAuth(
        SelectQuery $query,
        AuthProvider|array|string|int $auth_provider,
        array|string|null $username = null,
    ): SelectQuery {
        $query = $query->find('loginRoles');

        return $query->innerJoinWith('ExternalAuth', function (SelectQuery $q) use ($auth_provider, $username) {
            $q = $q->find('authProvider', authProvider: $auth_provider);
            if (!empty($username)) {
                $q = $q->where(fn(QueryExpression $exp) => $exp->in(
                    $this->ExternalAuth->aliasField('provider_username'),
                    (array)$username,
                ));
            }

            return $q;
        });
    }

    /**
     * Find users by role name or id.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object instance.
     * @param array $roles Array with role names or ids also as comma separated elements
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findRoles(SelectQuery $query, array|string $roles): SelectQuery
    {
        if (empty($roles)) {
            throw new BadFilterException(__d('bedita', 'Missing required parameter "{0}"', 'roles'));
        }

        return $query->innerJoinWith('Roles', function (SelectQuery $query) use ($roles) {
            $items = $this->rolesNamesIds((array)$roles);

            return $query->where(function (QueryExpression $exp) use ($items) {
                return $exp->or(function (QueryExpression $exp) use ($items) {
                    if (!empty($items['ids'])) {
                        $exp->in($this->Roles->aliasField('id'), $items['ids']);
                    }
                    if (!empty($items['names'])) {
                        $exp->in($this->Roles->aliasField('name'), $items['names']);
                    }

                    return $exp;
                });
            });
        });
    }

    /**
     * Create assoc array separating `names` and `ids`
     *
     * @param array $options Options array
     * @return array
     */
    protected function rolesNamesIds(array $options): array
    {
        $names = $ids = [];
        foreach ($options as $opt) {
            $items = (array)explode(',', (string)$opt);
            foreach ($items as $item) {
                if (is_numeric($item)) {
                    $ids[] = $item;
                } else {
                    $names[] = $item;
                }
            }
        }

        return compact('names', 'ids');
    }

    /**
     * Finder for my users. This only returns the currently logged in user.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object instance.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findMine(SelectQuery $query): SelectQuery
    {
        return $query->where(function (QueryExpression $exp) {
            return $exp->eq($this->aliasField((string)$this->getPrimaryKey()), LoggedUser::id());
        });
    }

    /**
     * Finder for valid login users
     * Valid attributes for `blocked`, `deleted` and `status` are checked
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object instance.
     * @return \Cake\ORM\Query\SelectQuery
     * @throws \Cake\Http\Exception\BadRequestException if `username` is missing
     */
    protected function findLogin(SelectQuery $query): SelectQuery
    {
        $status = [ObjectEntityStatus::On->value];
        if ((bool)Configure::read('Login.draft') === true) {
            $status[] = ObjectEntityStatus::Draft->value;
        }

        return $query
            ->where(function (QueryExpression $exp) use ($status) {
                return $exp
                    ->eq($this->aliasField('deleted'), false)
                    ->eq($this->aliasField('blocked'), false)
                    ->in($this->aliasField('status'), $status);
            });
    }

    /**
     * Finder for valid login users + associated roles via `contain`
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query object instance.
     * @return \Cake\ORM\Query\SelectQuery
     */
    protected function findLoginRoles(SelectQuery $query): SelectQuery
    {
        $query = $query->find('login');

        return $query->contain(['Roles']);
    }

    /**
     * Before delete checks: if record is not deletable, raise a ImmutableResourceException
     *
     * @param \Cake\Event\EventInterface $event The beforeSave event that was fired
     * @param \Cake\Datasource\EntityInterface $entity the entity that is going to be saved
     * @return void
     * @throws \BEdita\Core\Exception\ImmutableResourceException if entity is not deletable
     */
    public function beforeDelete(EventInterface $event, EntityInterface $entity): void
    {
        if ($entity->id === static::ADMIN_USER) {
            throw new ImmutableResourceException(__d('bedita', 'Could not delete "User" {0}', $entity->id));
        }
    }

    /**
     * Modify user entity to become anonymous and hidden
     *
     * @param \Cake\Datasource\EntityInterface $entity the entity to anonimize
     * @return \Cake\Datasource\EntityInterface|bool
     */
    protected function anonymizeUser(EntityInterface $entity): EntityInterface|bool
    {
        $notNull = $this->notNullableColumns($this);
        foreach ($this->inheritedTables() as $table) {
            $notNull = array_merge($notNull, $this->notNullableColumns($table));
        }
        $properties = array_diff((array)$entity->getVisible(), $notNull, ['type', '_optout']);
        foreach ($properties as $name) {
            $entity->set($name, null);
        }
        $deletedValue = self::DELETED_USER_PREFIX . $entity->get('id');
        $entity->set('username', $deletedValue);
        $entity->set('uname', $deletedValue);
        $entity->set('password', null);
        $entity->set('deleted', true);
        $entity->set('locked', true);

        $this->loadInto($entity, ['ExternalAuth']);
        array_walk(
            $entity->external_auth,
            function ($item): void {
                $this->ExternalAuth->deleteOrFail($item);
            },
        );

        return $this->save($entity, ['checkRules' => false]);
    }

    /**
     * Retrieve not nullable columns for a table
     *
     * @param \Cake\ORM\Table $table Table class
     * @return array
     */
    protected function notNullableColumns(CakeTable $table): array
    {
        $res = [];
        $schema = $table->getSchema();
        $columns = $schema->columns();
        foreach ($columns as $col) {
            if (!$schema->isNullable($col)) {
                $res[] = $col;
            }
        }

        return $res;
    }

    /**
     * {@inheritDoc}
     *
     * Override Table delete: in case of constraints avoid delete and anonymize user data
     */
    public function delete(EntityInterface $entity, $options = []): bool
    {
        $existsObject = $this->fetchTable('Objects')->exists([
            'OR' => ['created_by' => $entity->get('id'), 'modified_by' => $entity->get('id')],
        ]);
        $existsAnnotation = $this->fetchTable('Annotations')->exists(['user_id' => $entity->get('id')]);
        if (!$existsObject && !$existsAnnotation) {
            return parent::delete($entity, $options);
        }

        $this->beforeDelete(new Event('Model.beforeDelete'), $entity);

        return (bool)$this->anonymizeUser($entity);
    }

    /**
     * Before save checks: if record is not deletable and deletion is the update type, raise a ImmutableResourceException
     * Use cases:
     *  - trying to soft delete ADMIN_USER
     *  - logged user removing their account, but performing optout via `_optout` special property is allowed
     *  - `username` or `uname` cannot start with reserved `__deleted-` string
     *
     * @param \Cake\Event\EventInterface $event The beforeSave event that was fired
     * @param \Cake\Datasource\EntityInterface $entity the entity that is going to be saved
     * @return void
     * @throws \BEdita\Core\Exception\ImmutableResourceException if entity is not deletable and deletion is the update type
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity): void
    {
        if ($entity->deleted === true && $entity->id === static::ADMIN_USER) {
            throw new ImmutableResourceException(__d('bedita', 'Could not delete "User" {0}', $entity->id));
        }
        if ($entity->deleted === true && LoggedUser::id() === $entity->id && empty($entity->get('_optout'))) {
            throw new BadRequestException(__d('bedita', 'Logged users cannot delete their own account'));
        }
        foreach (['username', 'uname'] as $prop) {
            if (
                !($entity->get('deleted') && $entity->get('locked')) &&
                strpos((string)$entity->get($prop), self::DELETED_USER_PREFIX) === 0
            ) {
                throw new BadRequestException(
                    __d('bedita', '"{0}" cannot start with reserved word "{1}"', $prop, self::DELETED_USER_PREFIX),
                );
            }
        }
    }

    /**
     * If password is changed or created: check regexp rule if present
     *
     * @param \Cake\Event\EventInterface $event The event dispatched
     * @param \ArrayObject $data The input data to save
     * @return void
     * @throws \Cake\Http\Exception\BadRequestException if password is not valid
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data): void
    {
        if (isset($data['password'])) {
            $this->checkPasswordPolicy($data['password']);
        }
    }

    /**
     * Check password against `Auth.passwordPolicy` regexp rule, if present
     *
     * @param string $password The password to check
     * @return void
     * @throws \Cake\Http\Exception\BadRequestException if password is not valid
     */
    public function checkPasswordPolicy(string $password): void
    {
        $passwdRule = Configure::read('Auth.passwordPolicy.rule');
        if (!empty($passwdRule) && !preg_match($passwdRule, $password)) {
            throw new BadRequestException(__d('bedita', Configure::read('Auth.passwordPolicy.message')));
        }
    }
}
