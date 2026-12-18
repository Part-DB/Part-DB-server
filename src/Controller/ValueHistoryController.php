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

use App\Entity\Parts\Part;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Repository\PartValueHistoryRepository;
use App\Services\ValueHistory\ValueHistoryMetric;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Provides the value history of a part, for the chart on the part info page (as JSON) and as CSV download.
 * @see \App\Tests\Controller\ValueHistoryControllerTest
 */
final class ValueHistoryController extends AbstractController
{
    public function __construct(
        private readonly PartValueHistoryRepository $repository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Returns the history in the requested time range: either the last "days" days (0 for the whole history), or
     * from "from" to "to" (dates like 2026-12-31, each optional).
     * The values are grouped by what can be selected in the chart: one group per metric, or per parameter.
     */
    #[Route(path: '/part/{id}/value_history.{_format}', name: 'part_value_history', requirements: ['_format' => 'json|csv'],
        defaults: ['_format' => 'json'], methods: ['GET'])]
    public function history(Part $part, Request $request, string $_format): Response
    {
        $this->denyAccessUnlessGranted('read', $part);

        [$from, $to] = $this->getRange($request);
        $groups = $this->buildGroups($this->repository->findForPart($part, $from, $to));

        if ($_format === 'csv') {
            return $this->csvResponse($part, $groups);
        }

        return new JsonResponse([
            'from' => $from?->format('Y-m-d'),
            'to' => ($to ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
            'groups' => $groups,
        ]);
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function getRange(Request $request): array
    {
        $utc = new \DateTimeZone('UTC');
        if ($request->query->has('from') || $request->query->has('to')) {
            $parse = static function (string $value) use ($utc): ?\DateTimeImmutable {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);

                return $date !== false ? $date : null;
            };

            return [$parse($request->query->getString('from')), $parse($request->query->getString('to'))];
        }

        $days = max(0, $request->query->getInt('days'));

        return [$days > 0 ? new \DateTimeImmutable(sprintf('-%d days', $days), $utc) : null, null];
    }

    /**
     * @param  PartValueHistoryEntry[]  $entries  Ordered by metric, series and day
     * @return list<array{id: string, metric: string, label: string, unit: string, aggregation: ?string, sampled: bool,
     *     series: list<array{key: string, label: string, points: list<array{0: string, 1: ?float}>}>}>
     */
    private function buildGroups(array $entries): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $metric = $entry->getMetric();
            //Each parameter can be selected on its own, the series of the other metrics are selected together
            $group_id = $metric === ValueHistoryMetric::PARAMETER ? $metric->value.':'.$entry->getSeries() : $metric->value;
            $value = $entry->getValue();
            $unit = $entry->getUnit();
            if ($metric === ValueHistoryMetric::SUPPLIER_LEAD_TIME) {
                //The lead time is stored in days, but usually given in weeks
                $value = $value !== null ? round($value / 7, 2) : null;
                $unit = $this->translator->trans('value_history.unit.weeks');
            }

            if (!isset($groups[$group_id])) {
                $groups[$group_id] = [
                    'id' => $group_id,
                    'metric' => $metric->value,
                    'label' => $metric === ValueHistoryMetric::PARAMETER ? $entry->getLabel() : $metric->trans($this->translator),
                    'unit' => $unit,
                    'aggregation' => $metric->getAggregation(),
                    'sampled' => $metric->isSampled(),
                    'series' => [],
                ];
            }
            $key = $entry->getSeries();
            $groups[$group_id]['series'][$key] ??= ['key' => $key, 'label' => '', 'points' => []];
            //The newest label is shown, e.g. if the supplier was renamed
            $groups[$group_id]['series'][$key]['label'] = $entry->getLabel() !== '' ? $entry->getLabel() : $groups[$group_id]['label'];
            $groups[$group_id]['series'][$key]['points'][] = [$entry->getDay()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), $value];
        }

        return array_values(array_map(static fn(array $group): array => [...$group, 'series' => array_values($group['series'])], $groups));
    }

    /**
     * @param  list<array{label: string, unit: string, series: list<array{label: string, points: list<array{0: string, 1: ?float}>}>}>  $groups
     */
    private function csvResponse(Part $part, array $groups): Response
    {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            throw new \RuntimeException('Could not create the CSV file');
        }
        fputcsv($handle, ['date', 'value', 'series', 'unit', 'metric'], ';', escape: '');
        foreach ($groups as $group) {
            foreach ($group['series'] as $series) {
                foreach ($series['points'] as [$day, $value]) {
                    fputcsv($handle, [$day, $value === null ? '' : (string) $value, $series['label'], $group['unit'], $group['label']], ';', escape: '');
                }
            }
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        $response = new Response("\u{FEFF}".$csv, Response::HTTP_OK, ['Content-Type' => 'text/csv; charset=UTF-8']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('value_history_part_%d.csv', $part->getID())));

        return $response;
    }
}
