<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Services\LogSystem;

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\UserSystem\User;
use App\Services\ElementTypeNameGenerator;
use App\Services\UserSystem\CurrentUserProvider;
use App\Services\UserSystem\PermissionManager;
use App\Validator\Constraints\NoLockout;
use App\Validator\Constraints\UniqueEntityIgnoringOrphans;
use App\Validator\Constraints\UniquePartIpnConstraint;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks the state of the elements after an undo or revert operation. This must only be used for a preview, whose changes
 * are never saved, as some validators change the elements.
 *
 * Duplicates and the current user locking out themselves are errors. Everything else is only a warning, as old states can
 * violate rules that were added (or configured) later.
 * @see \App\Tests\Controller\LogUndoValidationTest
 */
final readonly class UndoValidator
{
    private const UNIQUE_CONSTRAINTS = [UniqueEntity::class, UniqueEntityIgnoringOrphans::class, UniquePartIpnConstraint::class];

    /** The validator of the permissions only corrects them. The other fields are set automatically */
    private const IGNORED_FIELDS = ['permissions', 'id', 'lastModified', 'addedDate'];

    public function __construct(
        private EntityManagerInterface $em,
        private ValidatorInterface $validator,
        private CurrentUserProvider $currentUserProvider,
        private PermissionManager $permissionManager,
        private ElementTypeNameGenerator $elementTypeNameGenerator,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Whether the current user can log in and change permissions. Must be called before and after applying the changes, to
     * find out if the user would lock out themselves.
     */
    public function canCurrentUserEditPermissions(): bool
    {
        $id = $this->currentUserProvider->getEffectiveUser()?->getID();
        //The user of the security token can be detached from the entity manager, and would not have the changes then
        $user = $id === null ? null : $this->em->find(User::class, $id);

        return $user !== null && !$user->isDisabled() && $this->permissionManager->inherit($user, 'users', 'edit_permissions') === true;
    }

    /**
     * Validates all changed fields of the loaded elements, and the undeleted elements. Must be called before the change
     * sets are computed, as validators need the original values.
     *
     * @param  bool  $could_edit_permissions The result of canCurrentUserEditPermissions() before the changes were applied
     * @return array{errors: list<array{label: string, field: string, message: string}>, warnings: list<array{label: string, field: string, message: string}>}
     */
    public function validate(RevertContext $context, bool $could_edit_permissions): array
    {
        $undeleted = $context->getAllUndeleted();
        /** @var \WeakMap<object, string[]> $changed The changed fields of each element */
        $changed = new \WeakMap();
        $elements = [];
        foreach ($this->em->getUnitOfWork()->getIdentityMap() as $loaded) {
            //The preview must always be the same
            ksort($loaded, SORT_NATURAL);
            foreach ($loaded as $element) {
                if (!$element instanceof AbstractDBElement || $element instanceof AbstractLogEntry || $this->em->isUninitializedObject($element)
                    || in_array($element, $undeleted, true) || in_array($element, $context->getRemoved(), true)) {
                    continue;
                }
                $fields = $this->getChangedFields($element);
                if ($fields !== []) {
                    $changed[$element] = $fields;
                    $elements[] = $element;
                }
            }
        }

        $result = ['errors' => [], 'warnings' => []];
        if ($could_edit_permissions && !$this->canCurrentUserEditPermissions()) {
            $result['errors'][] = ['label' => '', 'field' => '', 'message' => 'log.undo.preview.lockout'];
        }

        foreach ([...$elements, ...$undeleted] as $element) {
            foreach ($this->getViolations($element, $changed[$element] ?? null) as $violation) {
                $is_error = in_array($violation->getConstraint()::class, self::UNIQUE_CONSTRAINTS, true);
                if ($is_error && !$this->isStillDuplicate($element, $violation, $context, $changed)) {
                    continue;
                }
                $entry = [
                    'label' => $this->elementTypeNameGenerator->formatLabelHTMLForEntity($element),
                    'field' => $violation->getPropertyPath(),
                    'message' => (string) $violation->getMessage(),
                ];
                $type = $is_error ? 'errors' : 'warnings';
                if (!in_array($entry, $result[$type], true)) {
                    $result[$type][] = $entry;
                }
            }
        }

        foreach ($this->getDuplicatesAmongChanges([...$elements, ...$undeleted], $changed) as $entry) {
            if (!in_array($entry, $result['errors'], true)) {
                $result['errors'][] = $entry;
            }
        }

        return $result;
    }

    /**
     * The validators only compare an element with the database, which contains the state before the undo. So two elements
     * that are both changed by it (for example by renaming one and moving the other) could end up with the same values, without
     * any of them conflicting with the current state.
     *
     * @param  AbstractDBElement[]  $elements
     * @param  \WeakMap<object, string[]>  $changed
     * @return list<array{label: string, field: string, message: string}>
     */
    private function getDuplicatesAmongChanges(array $elements, \WeakMap $changed): array
    {
        /** @var array<string, list<array{AbstractDBElement, UniqueEntity}>> $groups */
        $groups = [];
        foreach ($elements as $element) {
            $metadata = $this->validator->getMetadataFor($element);
            assert($metadata instanceof ClassMetadataInterface);
            $class_metadata = $this->em->getClassMetadata($element::class);
            foreach ($metadata->findConstraints(Constraint::DEFAULT_GROUP) as $constraint) {
                if (!$constraint instanceof UniqueEntity) {
                    continue;
                }
                $fields = (array) $constraint->fields;
                $key = [];
                foreach ($fields as $field) {
                    $value = $class_metadata->getFieldValue($element, $field);
                    if ($value === null && $constraint->ignoreNull) {
                        continue 2;
                    }
                    $key[] = match (true) {
                        $value instanceof AbstractDBElement => '#'.($value->getID() ?? 'new'.spl_object_id($value)),
                        $value instanceof \BackedEnum => (string) $value->value,
                        is_scalar($value), $value === null => mb_strtolower((string) $value),
                        default => 'object'.spl_object_id($value),
                    };
                }
                $group = $class_metadata->rootEntityName.'|'.implode(',', $fields).'|'.json_encode($key, JSON_THROW_ON_ERROR);
                $groups[$group][] = [$element, $constraint];
            }
        }

        $result = [];
        foreach ($groups as $members) {
            $unique_elements = array_unique(array_map(static fn(array $member): int => spl_object_id($member[0]), $members));
            //At least one of them must have changed the fields, as problems that existed before are not reported
            $is_relevant = array_any($members, fn(array $member): bool => !isset($changed[$member[0]])
                || array_intersect((array) $member[1]->fields, $changed[$member[0]]) !== []);
            if (count($unique_elements) < 2 || !$is_relevant) {
                continue;
            }

            foreach ($members as [$element, $constraint]) {
                $result[] = [
                    'label' => $this->elementTypeNameGenerator->formatLabelHTMLForEntity($element),
                    'field' => $constraint->errorPath ?? (string) ((array) $constraint->fields)[0],
                    'message' => $this->translator->trans($constraint->message, [], 'validators'),
                ];
            }
        }

        return $result;
    }

    /**
     * @return string[] The names of the changed properties (without the fields of embedded objects)
     */
    private function getChangedFields(AbstractDBElement $element): array
    {
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($element);
        $result = [];
        foreach ($this->getFields($element) as $field) {
            $value = $this->em->getClassMetadata($element::class)->getFieldValue($element, $field);
            $old = $original[$field] ?? null;
            //Values like dates are replaced by equal objects, but comparing elements this way would be recursive
            $is_equal = $value === $old || (is_object($value) && is_object($old) && !$value instanceof AbstractDBElement && $value == $old);
            if (!$is_equal) {
                $result[] = explode('.', $field)[0];
            }
        }

        return array_values(array_unique(array_diff($result, self::IGNORED_FIELDS)));
    }

    /**
     * @return string[] The fields that are saved in the table of the element
     */
    private function getFields(AbstractDBElement $element): array
    {
        $metadata = $this->em->getClassMetadata($element::class);

        return [
            ...array_keys($metadata->fieldMappings),
            ...array_keys(array_filter($metadata->associationMappings, static fn(object $mapping): bool => $mapping instanceof ToOneOwningSideMapping)),
        ];
    }

    /**
     * @param  string[]|null  $changed_fields Null if the element is undeleted, so that everything has to be checked
     * @return iterable<ConstraintViolationInterface>
     */
    private function getViolations(AbstractDBElement $element, ?array $changed_fields): iterable
    {
        $metadata = $this->validator->getMetadataFor($element);
        assert($metadata instanceof ClassMetadataInterface);

        $fields = $changed_fields ?? array_unique(array_map(static fn(string $field): string => explode('.', $field)[0], $this->getFields($element)));
        foreach (array_diff($fields, self::IGNORED_FIELDS) as $field) {
            if ($metadata->hasPropertyMetadata($field)) {
                yield from $this->validator->validateProperty($element, $field);
            }
        }

        foreach ($metadata->findConstraints(Constraint::DEFAULT_GROUP) as $constraint) {
            //This would also complain, if the user was never allowed to edit permissions
            if ($constraint instanceof NoLockout) {
                continue;
            }
            $is_unique = $constraint instanceof UniqueEntity || $constraint instanceof UniqueEntityIgnoringOrphans;
            if ($is_unique && $changed_fields !== null && array_intersect((array) $constraint->fields, $changed_fields) === []) {
                continue;
            }

            foreach ($this->validator->validate($element, $constraint) as $violation) {
                //Do not complain about problems that existed before
                if ($is_unique || $changed_fields === null || in_array(preg_split('/[.\[]/', $violation->getPropertyPath())[0], $changed_fields, true)) {
                    yield $violation;
                }
            }
        }
    }

    /**
     * The validators search the duplicates in the database, but these elements could be changed or deleted by the undo too.
     * @param  \WeakMap<object, string[]>  $changed
     */
    private function isStillDuplicate(AbstractDBElement $element, ConstraintViolationInterface $violation, RevertContext $context, \WeakMap $changed): bool
    {
        $constraint = $violation->getConstraint();
        $fields = $constraint instanceof UniqueEntity || $constraint instanceof UniqueEntityIgnoringOrphans
            ? (array) $constraint->fields : [$violation->getPropertyPath()];

        return array_any((array) $violation->getCause(), static fn(object $other): bool => $other !== $element
            && !in_array($other, $context->getRemoved(), true)
            && array_intersect($fields, $changed[$other] ?? []) === []);
    }
}
