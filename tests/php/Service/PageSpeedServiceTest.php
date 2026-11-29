<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Service;

use DiveShop365\Lighthouse\Service\PageSpeedService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;

class PageSpeedServiceTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        LinkedStubRecord::class,
    ];

    private const TOKEN = 'secret-audit-token';

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    private ?string $previousToken = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousToken = Environment::getEnv('AUDIT_BYPASS_TOKEN') ?: null;
        Environment::setEnv('AUDIT_BYPASS_TOKEN', self::TOKEN);

        $config = SiteConfig::current_site_config();
        $config->LighthouseApiKey = 'test-key';
        $config->write();
    }

    protected function tearDown(): void
    {
        Environment::setEnv('AUDIT_BYPASS_TOKEN', $this->previousToken ?? '');
        parent::tearDown();
    }

    public function testStoredUrlOmitsAuditTokenButRequestCarriesIt(): void
    {
        $page = $this->makePage();

        $score = $this->service()->fetchAndStore($page, 'mobile');

        $this->assertNotNull($score);
        $this->assertSame($page->AbsoluteLink(), $score->URL, 'Stored URL should be the clean page URL');
        $this->assertStringNotContainsString(self::TOKEN, $score->URL);
        $this->assertSame($page->AbsoluteLink() . '?_audit=' . self::TOKEN, $this->auditedUrl());
    }

    public function testExistingQueryParamsAreKept(): void
    {
        $record = LinkedStubRecord::create(['Path' => '/trips/run?foo=bar']);
        $record->write();
        $link = Director::absoluteURL('/trips/run?foo=bar');

        $score = $this->service()->fetchAndStore($record, 'mobile');

        $this->assertSame($link, $score->URL);
        $this->assertSame($link . '&_audit=' . self::TOKEN, $this->auditedUrl());
    }

    public function testRequestsAgenticBrowsingCategory(): void
    {
        $this->service()->fetchAndStore($this->makePage(), 'mobile');

        $this->assertContains('category=agentic-browsing', explode('&', $this->history[0]['request']->getUri()->getQuery()));
    }

    /**
     * Mirrors Lighthouse's report fraction: an audit passes at score >= 0.9;
     * manual, not-applicable, informative and hidden audits are not counted.
     */
    public function testStoresAgenticBrowsingPassFraction(): void
    {
        $result = [
            'categories' => ['agentic-browsing' => ['score' => 1, 'auditRefs' => [
                ['id' => 'pass-binary', 'weight' => 1],
                ['id' => 'fail-binary', 'weight' => 1],
                ['id' => 'pass-numeric', 'weight' => 1],
                ['id' => 'not-applicable', 'weight' => 1],
                ['id' => 'manual', 'weight' => 0],
                ['id' => 'informative', 'weight' => 0],
                ['id' => 'hidden', 'weight' => 1, 'group' => 'hidden'],
            ]]],
            'audits' => [
                'pass-binary'    => ['score' => 1, 'scoreDisplayMode' => 'binary'],
                'fail-binary'    => ['score' => 0, 'scoreDisplayMode' => 'binary'],
                'pass-numeric'   => ['score' => 0.95, 'scoreDisplayMode' => 'numeric'],
                'not-applicable' => ['score' => null, 'scoreDisplayMode' => 'notApplicable'],
                'manual'         => ['score' => null, 'scoreDisplayMode' => 'manual'],
                'informative'    => ['score' => null, 'scoreDisplayMode' => 'informative'],
                'hidden'         => ['score' => 0, 'scoreDisplayMode' => 'binary'],
            ],
        ];

        $score = $this->service($result)->fetchAndStore($this->makePage(), 'mobile');

        $this->assertSame(2, (int) $score->AgenticPassed);
        $this->assertSame(3, (int) $score->AgenticAudits);
        $this->assertSame('2/3', $score->getAgenticFraction());
    }

    public function testAgenticFractionIsBlankWhenCategoryMissing(): void
    {
        $score = $this->service()->fetchAndStore($this->makePage(), 'mobile');

        $this->assertSame(0, (int) $score->AgenticAudits);
        $this->assertSame('', $score->getAgenticFraction());
    }

    private function makePage(): SiteTree
    {
        $page = SiteTree::create(['Title' => 'Audited', 'URLSegment' => 'audited']);
        $page->write();

        return $page;
    }

    /** @param array<string, mixed> $lighthouseResult */
    private function service(array $lighthouseResult = ['categories' => [], 'audits' => []]): PageSpeedService
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode(['lighthouseResult' => $lighthouseResult])),
        ]));
        $stack->push(Middleware::history($this->history));

        return new PageSpeedService(new Client(['handler' => $stack]));
    }

    /** The page URL that was sent to PageSpeed (its `url` query parameter). */
    private function auditedUrl(): string
    {
        $this->assertCount(1, $this->history, 'Exactly one PageSpeed request expected');
        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);

        return (string) $query['url'];
    }
}
