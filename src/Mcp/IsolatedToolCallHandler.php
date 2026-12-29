<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Mcp;

use App\Entity\UserSystem\User;
use App\Services\LogSystem\EventCommentHelper;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A client can send multiple tool calls in a single request (a JSON-RPC batch). They share the same entity manager, so
 * without this the changes of a rejected call would be saved together with the changes of the next successful one.
 *
 * @implements RequestHandlerInterface<mixed>
 */
#[AsDecorator('api_platform.mcp.handler')]
final readonly class IsolatedToolCallHandler implements RequestHandlerInterface
{
    /**
     * @param  RequestHandlerInterface<mixed>  $inner
     */
    public function __construct(
        #[AutowireDecorated]
        private RequestHandlerInterface $inner,
        private ManagerRegistry $registry,
        private TokenStorageInterface $tokenStorage,
        private EventCommentHelper $eventCommentHelper,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $this->inner->supports($request);
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        //Every call has its own log comment
        $this->eventCommentHelper->clearMessage();

        $successful = false;
        try {
            $response = $this->inner->handle($request, $session);
            $successful = $response instanceof Response
                && !($response->result instanceof CallToolResult && $response->result->isError);

            return $response;
        } finally {
            if (!$successful) {
                $this->discardChanges();
            }
        }
    }

    private function discardChanges(): void
    {
        $entityManager = $this->registry->getManager();
        //A failure inside a transaction closes the entity manager
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $entityManager = $this->registry->resetManager();
        } else {
            $entityManager->clear();
        }

        //The user was detached too, but the log entries of the following calls refer to it
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if ($user instanceof User && $user->getID() !== null) {
            $user = $entityManager->find(User::class, $user->getID());
            if ($user instanceof User) {
                $token->setUser($user);
            }
        }
    }
}
