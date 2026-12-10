<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Base\AbstractStructuralDBElement;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Deletes a structural element (e.g. a category) through the API, but only if it has no children. Their parent_id would
 * otherwise still refer to the deleted element, so the children must be moved or deleted first.
 *
 * @implements ProcessorInterface<AbstractStructuralDBElement, null>
 */
final readonly class StructuralElementRemoveProcessor implements ProcessorInterface
{
    /**
     * @param  ProcessorInterface<AbstractStructuralDBElement, null>  $removeProcessor
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof AbstractStructuralDBElement && !$data->getChildren()->isEmpty()) {
            throw new ConflictHttpException(sprintf(
                '"%s" still has %d child element(s) and cannot be deleted. Move or delete the children first.',
                $data->getName(),
                $data->getChildren()->count()
            ));
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}
