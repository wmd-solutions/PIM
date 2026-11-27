<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Services/DiaSearchService.php
 * Funkció: A PIM / DIA (dia.hu) katalógus DOM/XPath alapú lekérdezése, resolver link rekonstrukció és PDO gyorsítótárazás.
 */

namespace App\Services;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PDO;
use RuntimeException;

final class DiaSearchService
{
    private const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** @var array<string, string> */
    private const array HU_ASCII_MAP = [
        'á' => 'a', 'Á' => 'A', 'é' => 'e', 'É' => 'E', 'í' => 'i', 'Í' => 'I',
        'ó' => 'o', 'Ó' => 'O', 'ö' => 'o', 'Ö' => 'O', 'ő' => 'o', 'Ő' => 'O',
        'ú' => 'u', 'Ú' => 'U', 'ü' => 'u', 'Ü' => 'U', 'ű' => 'u', 'Ű' => 'U',
        'ä' => 'a', 'Ä' => 'A', 'ß' => 'ss', 'ç' => 'c', 'Ç' => 'C',
        'ô' => 'o', 'Ô' => 'O', 'î' => 'i', 'Î' => 'I', 'â' => 'a', 'Â' => 'A',
    ];

    public function __construct(
        private readonly AppConfig $config,
        private readonly DatabaseManager $db,
        private readonly DebugLogger $logger,
    ) {
    }

    /**
     * Normalizálja a keresőkifejezést és előállítja a gyorsítótár-kulcsot.
     */
    public function normalizeQueryKey(string $query): string
    {
        $trimmed = preg_replace('/\s+/u', ' ', trim($query)) ?? trim($query);
        return hash('sha256', mb_strtolower($trimmed, 'UTF-8'));
    }

    /**
     * Lekéri az érvényes gyorsítótárazott találatokat az adatbázisból (ha léteznek és nem jártak le).
     *
     * @return list<array{id: string, title: string, url: string, slug: string}>|null
     */
    public function getCachedResults(string $query): ?array
    {
        $hash = $this->normalizeQueryKey($query);
        $now = time();
        $pdo = $this->db->connection();

        $stmt = $pdo->prepare(
            'SELECT results_json FROM search_cache WHERE query_hash = :hash AND expires_at > :now LIMIT 1'
        );
        $stmt->execute([
            ':hash' => $hash,
            ':now' => $now,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !isset($row['results_json'])) {
            return null;
        }

        $updateHit = $pdo->prepare('UPDATE search_cache SET hit_count = hit_count + 1 WHERE query_hash = :hash');
        $updateHit->execute([':hash' => $hash]);

        $decoded = json_decode((string) $row['results_json'], true);
        return is_array($decoded) ? array_values($decoded) : null;
    }

    /**
     * Elmenti a találati listát az adatbázis gyorsítótárába.
     *
     * @param list<array{id: string, title: string, url: string, slug: string}> $results
     */
    public function saveCachedResults(string $query, array $results): void
    {
        $hash = $this->normalizeQueryKey($query);
        $cleanQuery = mb_substr(trim($query), 0, 250, 'UTF-8');
        $json = json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $now = time();
        $expiresAt = $now + $this->config->searchCacheTtlSeconds;

        $pdo = $this->db->connection();

        $del = $pdo->prepare('DELETE FROM search_cache WHERE query_hash = :hash');
        $del->execute([':hash' => $hash]);

        $ins = $pdo->prepare(
            'INSERT INTO search_cache (query_hash, query_text, results_json, result_count, hit_count, created_at, expires_at)
             VALUES (:hash, :qtext, :rjson, :rcount, 1, :created, :expires)'
        );
        $ins->execute([
            ':hash' => $hash,
            ':qtext' => $cleanQuery,
            ':rjson' => $json,
            ':rcount' => count($results),
            ':created' => $now,
            ':expires' => $expiresAt,
        ]);
    }

    /**
     * Teljes keresés végrehajtása (cím + szerző lekérdezés, deduplikálás és cache mentés).
     *
     * @return list<array{id: string, title: string, url: string, slug: string}>
     */
    public function searchLiveAndCache(string $query): array
    {
        $titleItems = $this->fetchSingleCatalogMode($query, 'title');
        $authorItems = $this->fetchSingleCatalogMode($query, 'author');
        $merged = $this->mergeUniqueBooks($titleItems, $authorItems);

        $this->saveCachedResults($query, $merged);

        return $merged;
    }

    /**
     * Egyetlen rész-lekérdezés ('title' vagy 'author') végrehajtása az aszinkron lépéses feldolgozóhoz,
     * hogy elkerüljük a proxy / tárhely 524 időtúllépéseket.
     *
     * @return list<array{id: string, title: string, url: string, slug: string}>
     */
    public function fetchSingleCatalogMode(string $query, string $mode): array
    {
        $encoded = urlencode(trim($query));
        $url = match ($mode) {
            'author' => 'https://dia.hu/katalogus?t=&g=All&a=' . $encoded,
            default => 'https://dia.hu/katalogus?t=' . $encoded . '&g=All&a=',
        };

        $this->logger->debug('DIA katalógus lekérés indítása', ['mode' => $mode, 'url' => $url]);

        $html = $this->fetchRemoteHtml($url);
        if ($html === '') {
            return [];
        }

        return $this->parseCatalogHtml($html);
    }

    /**
     * Két rész-találati lista egyesítése könyv-azonosító (ID) szerinti szigorú szűréssel.
     *
     * @param list<array{id: string, title: string, url: string, slug: string}> $first
     * @param list<array{id: string, title: string, url: string, slug: string}> $second
     * @return list<array{id: string, title: string, url: string, slug: string}>
     */
    public function mergeUniqueBooks(array $first, array $second): array
    {
        $seen = [];
        $merged = [];

        foreach (array_merge($first, $second) as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $merged[] = [
                'id' => $id,
                'title' => (string) ($item['title'] ?? 'Ismeretlen mű'),
                'url' => (string) ($item['url'] ?? ''),
                'slug' => (string) ($item['slug'] ?? ''),
            ];
        }

        return $merged;
    }

    /**
     * Szöveg ékezetmentesítése és URL-barát sluggá alakítása (intl kiterjesztés nélkül is működik).
     */
    public static function slugify(string $text): string
    {
        $converted = strtr($text, self::HU_ASCII_MAP);

        if (class_exists(\Transliterator::class)) {
            $trans = \Transliterator::createFromRules(
                ':: Any-Latin; :: Latin-ASCII; :: NFD; :: [:Nonspacing Mark:] Remove; :: NFC;',
                \Transliterator::FORWARD
            );
            if ($trans !== null) {
                $transliterated = $trans->transliterate($converted);
                if (is_string($transliterated)) {
                    $converted = $transliterated;
                }
            }
        }

        $slug = preg_replace('~[^\pL\d]+~u', '_', $converted) ?? '';
        $slug = trim($slug, '_');

        return $slug !== '' ? $slug : 'pim_dia_mu';
    }

    /**
     * @return list<array{id: string, title: string, url: string, slug: string}>
     */
    private function parseCatalogHtml(string $html): array
    {
        $previousLibxml = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');

        // UTF-8 kényszerítése, hogy a magyar ékezetes karakterek sose sérüljenek
        $utf8GuardedHtml = str_contains($html, '<?xml')
            ? $html
            : '<?xml encoding="UTF-8">' . $html;

        $loaded = @$dom->loadHTML($utf8GuardedHtml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxml);

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $links = $xpath->query('//a[@href]');
        if ($links === false) {
            return [];
        }

        $results = [];
        $seenIds = [];

        foreach ($links as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $href = trim($node->getAttribute('href'));
            $rawTitle = preg_replace('/\s+/u', ' ', trim($node->textContent)) ?? '';

            if ($rawTitle === '' || mb_strlen($rawTitle, 'UTF-8') < 2) {
                continue;
            }

            $lowerTitle = mb_strtolower($rawTitle, 'UTF-8');
            if (in_array($lowerTitle, ['olvasás', 'tovább', 'részletek', 'link'], true)) {
                $parentText = $node->parentNode ? trim($node->parentNode->textContent) : '';
                $cleanedParent = trim(str_ireplace($rawTitle, '', $parentText));
                if (mb_strlen($cleanedParent, 'UTF-8') >= 3) {
                    $rawTitle = preg_replace('/\s+/u', ' ', $cleanedParent) ?? $rawTitle;
                } else {
                    continue;
                }
            }

            $parsed = $this->extractBookFromHref($href, $rawTitle);
            if ($parsed === null || isset($seenIds[$parsed['id']])) {
                continue;
            }

            $seenIds[$parsed['id']] = true;
            $displayTitle = $this->beautifyTitle($rawTitle, $parsed['slug']);

            $results[] = [
                'id' => $parsed['id'],
                'title' => $displayTitle,
                'url' => $parsed['url'],
                'slug' => $parsed['slug'],
            ];
        }

        return $results;
    }

    /**
     * @return array{id: string, url: string, slug: string}|null
     */
    private function extractBookFromHref(string $href, string $title): ?array
    {
        // 1. Közvetlen reader.dia.hu dokumentum link
        if (preg_match('~reader\.dia\.hu/document/([^/?#]+)~i', $href, $matches) === 1) {
            $slugFull = $matches[1];
            if (preg_match('/-(\d+)$/', $slugFull, $idMatch) === 1) {
                $normalizedUrl = str_starts_with($href, 'http')
                    ? $href
                    : 'https://reader.dia.hu/document/' . $slugFull;

                return [
                    'id' => $idMatch[1],
                    'url' => $normalizedUrl,
                    'slug' => $slugFull,
                ];
            }
        }

        // 2. PIM Resolver link (pl. resolver.pim.hu/dia.pim.hu_70_7508)
        if (str_contains($href, 'resolver.pim.hu') && preg_match('/dia\.pim\.hu_(\d+)_/i', $href, $idMatch) === 1) {
            $bookId = $idMatch[1];
            $generatedSlug = self::slugify($title) . '-' . $bookId;

            return [
                'id' => $bookId,
                'url' => 'https://reader.dia.hu/document/' . $generatedSlug,
                'slug' => $generatedSlug,
            ];
        }

        return null;
    }

    private function beautifyTitle(string $title, string $slug): string
    {
        if ($title === $slug) {
            $pretty = str_replace(['_', '-'], [' ', ' - '], $title);
            $pretty = preg_replace('/\s*-\s*\d+$/', '', $pretty) ?? $pretty;
            return mb_convert_case(trim($pretty), MB_CASE_TITLE, 'UTF-8');
        }

        return $title;
    }

    private function fetchRemoteHtml(string $url): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nem sikerült inicializálni a cURL kapcsolatot.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING => '',
        ]);

        $response = curl_exec($ch);
        $errno = curl_errno($ch);

        // Ha a megosztott tárhelyen hiányos a helyi CA tanúsítványtár (60 / 77), egyszer megpróbáljuk lazított SSL ellenőrzéssel
        if ($response === false && in_array($errno, [60, 77], true)) {
            $this->logger->warning('Helyi CA tanúsítvány hiba, újrapróbálás dia.hu eléréséhez', ['errno' => $errno]);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $response = curl_exec($ch);
            $errno = curl_errno($ch);
        }

        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errText = curl_error($ch);

        if (!is_string($response) || $response === '' || $httpCode >= 400) {
            $this->logger->warning('DIA katalógus válasz hiba', [
                'http_code' => $httpCode,
                'errno' => $errno,
                'error' => $errText,
            ]);
            return '';
        }

        return $response;
    }
}