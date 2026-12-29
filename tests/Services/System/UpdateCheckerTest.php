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

namespace App\Tests\Services\System;

use App\Services\System\GitVersionInfoProvider;
use App\Services\System\InstallationTypeDetector;
use App\Services\System\UpdateAvailableFacade;
use App\Services\System\UpdateChecker;
use App\Settings\SystemSettings\PrivacySettings;
use App\Tests\SettingsTestHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shivas\VersioningBundle\Service\VersionManagerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Version\Version;

final class UpdateCheckerTest extends TestCase
{
    public function testLatestVersionIsTheHighestAndNotTheNewestRelease(): void
    {
        $checker = $this->createChecker(['v2.22.6', 'v3.1.0-beta1', 'v3.0.1', 'v3.0.0'], '3.0.0');

        self::assertSame('v3.0.1', $checker->getLatestVersion()['tag'] ?? null);
        self::assertSame('v3.1.0-beta1', $checker->getLatestVersion(true)['tag'] ?? null);
        self::assertTrue($this->createFacade($checker)->isUpdateAvailable());
    }

    public function testTagsWithoutVersionAreIgnored(): void
    {
        $checker = $this->createChecker(['nightly', 'v3.0.1'], '3.0.0');
        self::assertSame('v3.0.1', $checker->getLatestVersion()['tag'] ?? null);

        $checker = $this->createChecker(['nightly'], '3.0.0');
        self::assertNull($checker->getLatestVersion());
        self::assertFalse($this->createFacade($checker)->isUpdateAvailable());
    }

    public function testCachedReleasesDoNotDependOnTheFirstLimit(): void
    {
        $tags = array_map(static fn (int $minor): string => 'v2.'.$minor.'.0', range(25, 1));
        $checker = $this->createChecker($tags, '3.0.0');

        self::assertCount(10, $checker->getAvailableReleases(10));
        self::assertCount(20, $checker->getAvailableReleases(20));
        self::assertCount(25, $checker->getAvailableReleases());
    }

    private function createFacade(UpdateChecker $checker): UpdateAvailableFacade
    {
        return new UpdateAvailableFacade($this->createSettings(), $checker);
    }

    private function createSettings(): PrivacySettings
    {
        $settings = SettingsTestHelper::createSettingsDummy(PrivacySettings::class);
        $settings->checkForUpdates = true;

        return $settings;
    }

    private function createChecker(array $tags, string $currentVersion): UpdateChecker
    {
        $versionManager = $this->createStub(VersionManagerInterface::class);
        $versionManager->method('getVersion')->willReturn(Version::fromString($currentVersion));

        //Like GitHub, only return as many releases as requested
        $httpClient = new MockHttpClient(static fn (string $method, string $url, array $options): JsonMockResponse => new JsonMockResponse(
            array_map(static fn (string $tag): array => [
                'tag_name' => $tag,
                'html_url' => 'https://example.com/'.$tag,
                'published_at' => '2026-12-01T00:00:00Z',
                'prerelease' => str_contains($tag, '-'),
            ], array_slice($tags, 0, $options['query']['per_page']))
        ));

        return new UpdateChecker($httpClient, new ArrayAdapter(), $versionManager, $this->createSettings(), new NullLogger(),
            $this->createStub(InstallationTypeDetector::class),
            new GitVersionInfoProvider(sys_get_temp_dir()), false, sys_get_temp_dir());
    }
}
