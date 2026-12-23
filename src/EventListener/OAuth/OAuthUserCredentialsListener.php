<?php

declare(strict_types=1);

namespace App\EventListener\OAuth;

use App\Entity\UserSystem\OAuthClientGrantPreference;
use App\Entity\UserSystem\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;

/**
 * OAuth2 tokens, codes and consent preferences only reference users by their username. Remove them, when a username
 * gets free (the user is deleted or renamed), so that nobody else can inherit them by getting that name.
 * They are removed for newly created users too, to get rid of leftovers from before this was done.
 */
#[AsEntityListener(event: Events::postPersist, method: 'postPersist', entity: User::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: User::class)]
#[AsEntityListener(event: Events::postRemove, method: 'postRemove', entity: User::class)]
final class OAuthUserCredentialsListener
{
    public function postPersist(User $user, PostPersistEventArgs $args): void
    {
        $this->deleteCredentials($args->getObjectManager(), $user->getUserIdentifier());
    }

    public function postUpdate(User $user, PostUpdateEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $change = $em->getUnitOfWork()->getEntityChangeSet($user)['name'] ?? null;
        if ($change === null) {
            return;
        }

        foreach ($change as $name) {
            $this->deleteCredentials($em, (string) $name);
        }
    }

    public function postRemove(User $user, PostRemoveEventArgs $args): void
    {
        $this->deleteCredentials($args->getObjectManager(), $user->getUserIdentifier());
    }

    private function deleteCredentials(EntityManagerInterface $em, string $userIdentifier): void
    {
        //Refresh tokens first, as they reference the access tokens
        $em->createQuery(sprintf('DELETE FROM %s rt WHERE rt.accessToken IN (SELECT at.identifier FROM %s at WHERE at.userIdentifier = :user)',
            RefreshToken::class, AccessToken::class))
            ->execute(['user' => $userIdentifier]);

        foreach ([AccessToken::class, AuthorizationCode::class, OAuthClientGrantPreference::class] as $class) {
            $em->createQuery(sprintf('DELETE FROM %s c WHERE c.userIdentifier = :user', $class))
                ->execute(['user' => $userIdentifier]);
        }
    }
}
