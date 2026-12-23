<?php

namespace App\Providers;

use App\Providers\Contracts\MediaProviderInterface;
use App\Providers\Contracts\MediaProviderPropertiesInterface;
use App\Providers\Contracts\MediaProviderRulesInterface;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

class AnimeFireProvider implements MediaProviderInterface, MediaProviderPropertiesInterface, MediaProviderRulesInterface
{
    public const BASE_URL = 'https://api.animefire.one';

    private const SITE_URL = 'https://animefire.one';
    private const MAX_SEARCH_PAGES = 10;

    public function searchEpisode(int $episodeNumber, int $season, string $slug): array
    {
        try {
            $anime = $this->findAnime($slug);
            if ($anime === null || empty($anime['id'])) {
                error_log('[AnimeFire] Anime não encontrado para slug: '.$slug);
                return [];
            }

            $details = $this->getJson('/anime/'.rawurlencode((string) $anime['id']));
            $data = $details['data'];

            if (!isset($data['format']) || !is_string($data['format'])) {
                throw new \UnexpectedValueException('Ficha do AnimeFire sem data.format válido.');
            }
            if (!isset($data['episodes']) || !is_array($data['episodes'])) {
                throw new \UnexpectedValueException('Ficha do AnimeFire sem data.episodes válido.');
            }

            $format = strtolower($data['format']);
            $selectedEpisode = null;

            if ($format === 'movie') {
                if ($season !== 1 || $episodeNumber !== 1 || count($data['episodes']) !== 1) {
                    error_log('[AnimeFire] Filme não corresponde ao episódio solicitado: '.$slug);
                    return [];
                }
                $selectedEpisode = reset($data['episodes']);
            } elseif ($format === 'tv') {
                foreach ($data['episodes'] as $episode) {
                    if (!is_array($episode) || empty($episode['id'])) {
                        continue;
                    }
                    if (!isset($episode['season'], $episode['number'])) {
                        throw new \UnexpectedValueException('Episódio sem season/number no AnimeFire.');
                    }
                    if ((int) $episode['season'] === $season
                        && (int) $episode['number'] === $episodeNumber) {
                        $selectedEpisode = $episode;
                        break;
                    }
                }
            } else {
                throw new \UnexpectedValueException('Formato de mídia desconhecido no AnimeFire: '.$format);
            }

            if (!is_array($selectedEpisode) || empty($selectedEpisode['id'])) {
                error_log(sprintf('[AnimeFire] Episódio não encontrado: %s temporada %d episódio %d', $slug, $season, $episodeNumber));
                return [];
            }

            $playback = $this->getJson('/episode/'.rawurlencode((string) $selectedEpisode['id']));
            if (!isset($playback['data']['streams']) || !is_array($playback['data']['streams'])) {
                throw new \UnexpectedValueException('Resposta do episódio sem data.streams válido.');
            }

            $streams = array_values(array_filter(
                $playback['data']['streams'],
                static fn ($stream): bool => is_array($stream)
                    && (($stream['is_offline'] ?? false) !== true)
                    && !empty($stream['url'])
                    && is_string($stream['url'])
            ));

            usort($streams, static function (array $a, array $b): int {
                $aDub = str_contains(strtolower((string) ($a['audio'] ?? '')), 'dublado');
                $bDub = str_contains(strtolower((string) ($b['audio'] ?? '')), 'dublado');
                return (int) $bDub <=> (int) $aDub;
            });

            $endpoint = self::BASE_URL.'/episode/'.rawurlencode((string) $selectedEpisode['id']);
            $result = [];
            foreach ($streams as $stream) {
                $result[] = [
                    'error' => false,
                    'searched_endpoint' => $endpoint,
                    'episode' => $stream['url'],
                ];
            }

            if ($result === []) {
                error_log('[AnimeFire] Episódio localizado, mas sem streams online: '.$endpoint);
            }

            return $result;
        } catch (\Throwable $exception) {
            error_log('[AnimeFire] '.$exception::class.': '.$exception->getMessage());
            return [];
        }
    }

    private function findAnime(string $slug): ?array
    {
        $target = $this->normalizeTitle(str_replace('-', ' ', $slug));
        if ($target === '') {
            return null;
        }

        $bestAnime = null;
        $bestScore = 0.0;
        $lastPage = self::MAX_SEARCH_PAGES;

        for ($page = 1; $page <= min($lastPage, self::MAX_SEARCH_PAGES); $page++) {
            $response = $this->getJson('/animes/pesquisar', [
                'q' => str_replace('-', ' ', $slug),
                'page' => $page,
            ]);

            if (!isset($response['data']) || !is_array($response['data'])) {
                throw new \UnexpectedValueException('Pesquisa do AnimeFire sem data em formato de lista.');
            }

            foreach ($response['data'] as $anime) {
                if (!is_array($anime) || empty($anime['id'])) {
                    continue;
                }

                $titles = $anime['titles'] ?? [];
                if (!is_array($titles)) {
                    continue;
                }

                foreach ($titles as $title) {
                    if (!is_string($title) || trim($title) === '') {
                        continue;
                    }
                    $normalized = $this->normalizeTitle($title);
                    if ($normalized === $target) {
                        return $anime;
                    }

                    similar_text($target, $normalized, $percent);
                    if ($percent > $bestScore) {
                        $bestScore = $percent;
                        $bestAnime = $anime;
                    }
                }
            }

            $reportedLastPage = $response['meta']['last_page'] ?? null;
            if (is_numeric($reportedLastPage)) {
                $lastPage = max(1, min((int) $reportedLastPage, self::MAX_SEARCH_PAGES));
            } elseif (count($response['data']) < 1) {
                break;
            }
        }

        // Evita escolher um anime apenas por uma correspondência fraca.
        return $bestScore >= 88.0 ? $bestAnime : null;
    }

    private function getJson(string $path, array $query = []): array
    {
        $client = new Client([
            'timeout' => 15,
            'connect_timeout' => 8,
            'http_errors' => true,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'Mozilla/5.0 (Linux; Android 12) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36',
                'Origin' => self::SITE_URL,
                'Referer' => self::SITE_URL.'/',
            ],
        ]);

        $response = $client->request('GET', self::BASE_URL.$path, [
            'query' => $query + ['v' => '3'],
        ]);
        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data) || !array_key_exists('data', $data)) {
            throw new \UnexpectedValueException('Resposta JSON inválida ou sem campo data em '.$path.'.');
        }

        return $data;
    }

    private function normalizeTitle(string $value): string
    {
        $value = trim($value);
        $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = strtolower($converted !== false ? $converted : $value);
        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
    }

    public function isEmbed(): bool { return false; }
    public function hasAds(): bool { return false; }
    public function name(): string { return 'AnimeFire'; }
    public function slug(): string { return 'anime-fire'; }
    public function baseUrl(): string { return self::BASE_URL; }
    public function searchRequestMethod(): string { return 'GET'; }
    public function getSearchEpisodeEndpoint(int $episode, int $season, string $slug): string
    {
        return self::BASE_URL.'/animes/pesquisar?q='.rawurlencode(str_replace('-', ' ', $slug));
    }
    public function canUsePrefix(): bool { return false; }
    public function canUseSuffix(): bool { return false; }
    public function mustSerializeEpisode(): bool { return false; }
    public function mustHandleResponse(): bool { return false; }
    public function responseHasError(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 400;
    }
}
