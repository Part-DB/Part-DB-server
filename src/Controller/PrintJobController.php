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

namespace App\Controller;

use App\Controller\Helpers\SafeRedirectTrait;
use App\Entity\LabelSystem\LabelProfile;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Entity\UserSystem\RemoteClient;
use App\Services\LabelSystem\PrintJobManager;
use App\Settings\LabelSystem\PrintAgentSettings;
use Doctrine\ORM\EntityManagerInterface;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Security\RemoteClientVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * Sends labels to print agents, which fetch their print jobs from Part-DB, and lets users manage their own agents.
 */
#[Route(path: '/label')]
class PrintJobController extends AbstractController
{
    use SafeRedirectTrait;

    public function __construct(private readonly PrintJobManager $printJobManager, private readonly PrintAgentSettings $settings)
    {
    }

    #[Route(path: '/{profile}/print/{agent}', name: 'label_print', requirements: ['profile' => '\d+', 'agent' => '\d+'], methods: ['POST'])]
    public function print(LabelProfile $profile, RemoteClient $agent, Request $request): Response
    {
        $this->checkRequest($request);
        $this->checkAgent($agent, RemoteClientVoter::SEND);

        $elementType = $request->request->getEnum('target_type', LabelSupportedElement::class) ?? $profile->getOptions()->getSupportedElement();
        $elementIds = $request->request->getString('target_id');
        $printer = $request->request->getString('printer');

        try {
            $count = $this->printJobManager->print($agent, $profile, $elementType, $elementIds, $printer === '' ? null : $printer);
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        $online = $this->printJobManager->isOnline($agent);
        $this->addFlash(
            $online ? 'success' : 'warning',
            t($online ? 'label_generator.print_job.sent' : 'label_generator.print_job.sent_offline', [
                '%count%' => $count,
                '%agent%' => $agent->getDisplayName(),
            ])
        );

        return $this->safeRedirect($request->request->get('_redirect'), 'label_dialog_profile', [
            'profile' => $profile->getID(),
            'target_id' => $elementIds,
        ], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/agent/{agent}/remove', name: 'label_agent_remove', requirements: ['agent' => '\d+'], methods: ['POST'])]
    public function remove(RemoteClient $agent, Request $request, RemoteClientManagerInterface $clientManager): Response
    {
        $this->checkRequest($request);
        $this->checkAgent($agent, RemoteClientVoter::MANAGE);

        $clientManager->delete($agent);
        $this->addFlash('success', t('label_generator.agent.removed'));

        return $this->redirectToRoute('label_agent', status: Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/agent/{agent}/share', name: 'label_agent_share', requirements: ['agent' => '\d+'], methods: ['POST'])]
    public function share(RemoteClient $agent, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->checkRequest($request);
        $this->checkAgent($agent, RemoteClientVoter::MANAGE);

        $agent->setShared($request->request->getBoolean('shared'));
        $entityManager->flush();
        $this->addFlash('success', t($agent->isShared() ? 'label_generator.agent.shared.success' : 'label_generator.agent.unshared.success', [
            '%agent%' => $agent->getDisplayName(),
        ]));

        return $this->redirectToRoute('label_agent', status: Response::HTTP_SEE_OTHER);
    }

    private function checkRequest(Request $request): void
    {
        if (!$this->settings->printJobsEnabled) {
            throw $this->createNotFoundException('Print jobs are not enabled on this instance.');
        }
        $this->denyAccessUnlessGranted('@labels.create_labels');
        if (!$this->isCsrfTokenValid('print_job', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }
    }

    /**
     * Agents that are not available to the user are reported as missing, so that nobody can find out which ones exist.
     */
    private function checkAgent(RemoteClient $agent, string $attribute): void
    {
        if (!$this->isGranted($attribute, $agent)) {
            throw $this->createNotFoundException();
        }
    }
}
