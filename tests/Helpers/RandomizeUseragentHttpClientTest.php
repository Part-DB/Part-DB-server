<?php

declare(strict_types=1);

namespace App\Tests\Helpers;

use App\Helpers\RandomizeUseragentHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RandomizeUseragentHttpClientTest extends TestCase
{
    public function testRetriesUseAnotherUserAgentAndKeepCustomHeaders(): void
    {
        $user_agents = [];
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use (&$user_agents): MockResponse {
            $this->assertContains('X-Custom: test', $options['headers']);
            foreach ($options['headers'] as $header) {
                if (str_starts_with($header, 'User-Agent: ')) {
                    $user_agents[] = $header;
                }
            }

            return new MockResponse('', ['http_code' => 403]);
        });

        $client = new RandomizeUseragentHttpClient($mock, 3);
        $client->request('GET', 'https://example.com', ['headers' => ['X-Custom' => 'test']]);

        $this->assertCount(4, $user_agents);
        $this->assertCount(4, array_unique($user_agents));
    }
}
