<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Service;

use DiveShop365\Lighthouse\Model\LighthouseScore;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

class PageSpeedService
{
    private const API_URL = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** Lighthouse's pass threshold for an audit score (report-utils RATINGS.PASS). */
    private const AUDIT_PASS_SCORE = 0.9;

    private ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client(['timeout' => 120]);
    }

    public function fetchAndStore(DataObject $record, string $strategy = 'mobile'): ?LighthouseScore
    {
        $apiKey = SiteConfig::current_site_config()->LighthouseApiKey;
        if (!$apiKey) {
            return null;
        }

        $url = $this->resolveUrl($record);
        if (!$url) {
            return null;
        }

        $queryString = http_build_query([
            'url' => $this->withAuditToken($url),
            'key' => $apiKey,
            'strategy' => $strategy,
        ]) . '&category=performance&category=accessibility&category=best-practices&category=seo'
            . '&category=agentic-browsing';

        $response = $this->client->request('GET', self::API_URL . '?' . $queryString);

        $data = json_decode((string) $response->getBody(), true);
        $categories = $data['lighthouseResult']['categories'] ?? [];
        $audits = $data['lighthouseResult']['audits'] ?? [];

        $score = LighthouseScore::create();
        $score->PageID = $record->ID;
        $score->PageClass = get_class($record);
        $score->URL = $url;
        $score->Strategy = $strategy;
        $score->Performance = (int) round(($categories['performance']['score'] ?? 0) * 100);
        $score->Accessibility = (int) round(($categories['accessibility']['score'] ?? 0) * 100);
        $score->BestPractices = (int) round(($categories['best-practices']['score'] ?? 0) * 100);
        $score->SEO = (int) round(($categories['seo']['score'] ?? 0) * 100);
        [$score->AgenticPassed, $score->AgenticAudits] = $this->categoryFraction(
            $categories['agentic-browsing'] ?? [],
            $audits
        );
        $score->FCP = $audits['first-contentful-paint']['displayValue'] ?? '';
        $score->LCP = $audits['largest-contentful-paint']['displayValue'] ?? '';
        $score->CLS = $audits['cumulative-layout-shift']['displayValue'] ?? '';
        $score->TBT = $audits['total-blocking-time']['displayValue'] ?? '';
        $score->SpeedIndex = $audits['speed-index']['displayValue'] ?? '';
        $score->RawJSON = json_encode($data);
        $score->ScannedAt = date('Y-m-d H:i:s');
        $score->write();

        return $score;
    }

    /**
     * [passed, counted] audits for a fraction-scored category, computed the way
     * Lighthouse's report does (calculateCategoryFraction): hidden, manual,
     * not-applicable and informative audits are not counted.
     *
     * @param array<string, mixed> $category
     * @param array<string, mixed> $audits
     * @return array{0:int, 1:int}
     */
    private function categoryFraction(array $category, array $audits): array
    {
        $passed = 0;
        $counted = 0;
        foreach ($category['auditRefs'] ?? [] as $ref) {
            $audit = $audits[$ref['id'] ?? ''] ?? [];
            $mode = $audit['scoreDisplayMode'] ?? '';
            if (($ref['group'] ?? '') === 'hidden' || in_array($mode, ['manual', 'notApplicable', 'informative'], true)) {
                continue;
            }
            $counted++;
            if ($mode !== 'error' && (float) ($audit['score'] ?? 0) >= self::AUDIT_PASS_SCORE) {
                $passed++;
            }
        }

        return [$passed, $counted];
    }

    private function resolveUrl(DataObject $record): ?string
    {
        $url = null;
        if ($record->hasMethod('AbsoluteLink')) {
            $url = $record->AbsoluteLink();
        } elseif ($record->hasMethod('Link')) {
            $url = Director::absoluteURL($record->Link());
        }

        if (!$url) {
            return null;
        }

        // Google's PageSpeed API cannot reach local dev domains
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        if (str_ends_with($host, '.local.test')) {
            return null;
        }

        return $url;
    }

    /**
     * The URL PageSpeed should load: the page URL plus the audit bypass token
     * on non-live environments behind auth. Only ever sent to PageSpeed, never
     * stored, so saved scores keep the clean page URL.
     */
    private function withAuditToken(string $url): string
    {
        $token = Environment::getEnv('AUDIT_BYPASS_TOKEN');
        if (!$token || Director::isLive()) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . '_audit=' . urlencode($token);
    }
}
