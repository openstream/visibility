<?php

declare(strict_types=1);

namespace Openstream\Visibility\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Openstream\Visibility\Provider\DataForSeoClient;
use Openstream\Visibility\Provider\DataForSeoGeoProvider;
use Openstream\Visibility\Provider\MentionAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * Ausfälle dürfen nicht als «nicht erwähnt» in der DB landen: Ein Task-Fehler (z. B. leeres
 * Guthaben) kommt mit HTTP 200 und Top-Level 20000 zurück.
 */
final class DataForSeoGeoProviderTest extends TestCase
{
    private function provider(array $bodies): DataForSeoGeoProvider
    {
        $mock = new MockHandler(array_map(
            static fn(array $b) => new Response(200, [], json_encode($b)),
            $bodies
        ));
        $dfs = new DataForSeoClient('x', 'y', new Client(['handler' => HandlerStack::create($mock)]));
        return new DataForSeoGeoProvider($dfs, new MentionAnalyzer('openstream.ch', ['openstream']), 'chatgpt');
    }

    private static function ok(string $text): array
    {
        return ['status_code' => 20000, 'tasks' => [[
            'status_code' => 20000,
            'result' => [['items' => [['sections' => [['text' => $text]]]]]],
        ]]];
    }

    private static function taskFail(): array
    {
        return ['status_code' => 20000, 'tasks' => [['status_code' => 40200, 'status_message' => 'Payment Required.']]];
    }

    public function testTaskErrorIsDetected(): void
    {
        $this->assertNull(DataForSeoClient::taskError(self::ok('x')));
        $this->assertSame('40200 — Payment Required.', DataForSeoClient::taskError(self::taskFail()));
        $this->assertNotNull(DataForSeoClient::taskError(['tasks' => []]));
    }

    public function testAllPromptsFailingThrowsInsteadOfReturningEmpty(): void
    {
        $p = $this->provider([self::taskFail(), self::taskFail()]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('alle 2 Prompts fehlgeschlagen: 40200');
        $p->collect([1 => 'Frage eins', 2 => 'Frage zwei']);
    }

    public function testPartialFailureKeepsResultsAndCountsFailures(): void
    {
        $p = $this->provider([self::ok('Openstream ist bekannt.'), self::taskFail()]);
        $out = $p->collect([1 => 'Frage eins', 2 => 'Frage zwei']);
        $this->assertCount(1, $out); // der fehlgeschlagene Prompt wird NICHT als «nicht erwähnt» gespeichert
        $this->assertTrue($out[0]->mentioned);
        $this->assertSame(1, $p->failures());
    }
}
