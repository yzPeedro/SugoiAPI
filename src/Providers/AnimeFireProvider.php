<?php

namespace App\Providers;

use App\Providers\Contracts\MediaProviderInterface;
use App\Providers\Contracts\MediaProviderPropertiesInterface;
use App\Providers\Contracts\MediaProviderRulesInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Client;

class AnimeFireProvider implements MediaProviderInterface, MediaProviderPropertiesInterface, MediaProviderRulesInterface
{
    public const BASE_URL = 'https://api.animefire.one';

    private const SITE_URL = 'https://animefire.one';
    private const API_VERSION = '3';

    public function searchEpisode(int $episodeNumber, int $season, string $slug): array
    {
        try {
            $anime = $this->findAnime($slug);
            if ($anime === null || empty($anime['id'])) {
                return [];
            }

            $details = $this->getJson('/anime/'.rawurlencode((string) $anime['id']));
            $episodes = $details['data']['episodes'] ?? [];
            $selectedEpisode = null;

            foreach ($episodes as $episode) {
                if ((int) ($episode['season'] ?? 1) === $season
                    && (int) ($episode['number'] ?? 0) === $episodeNumber
                    && !empty($episode['id'])) {
                    $selectedEpisode = $episode;
                    break;
                }
            }

            if ($selectedEpisode === null) {
                return [];
            }

            $playback = $this->getJson('/episode/'.rawurlencode((string) $selectedEpisode['id']));
            $streams = $playback['data']['streams'] ?? [];
            $streams = array_values(array_filter($streams, static fn (array $stream): bool =>
                empty($stream['is_offline']) && !empty($stream['url'])
            ));

            // Preferir áudio dublado, mantendo outras opções como alternativas.
            usort($streams, static fn (array $a, array $b): int =>
                (int) !str_contains(strtolower((string) ($a['audio'] ?? '')), 'dublado')
                <=> (int) !str_contains(strtolower((string) ($b['audio'] ?? '')), 'dublado')
            );

            $result = [];
            $endpoint = self::BASE_URL.'/episode/'.rawurlencode((string) $selectedEpisode['id']);
            foreach ($streams as $stream) {
                $result[] = [
                    'error' => false,
                    'searched_endpoint' => $endpoint,
                    'episode' => (string) $stream['url'],
                ];
            }

            return $result;
        } catch (\Throwable) {
            // Falha na fonte ou mudança de contrato: não derrubar a resposta da API.
            return [];
        }
    }

    private function findAnime(string $slug): ?array
    {
        $target = $this->normalizeTitle($slug);
        if ($target === '') {
            return null;
        }

        $page = 1;
        $lastPage = 1;
        do {
            $response = $this->getJson('/animes/pesquisar', [
                'q' => str_replace('-', ' ', $slug),
                'page' => $page,
            ]);

            foreach (($response['data'] ?? []) as $anime) {
                $titles = $anime['titles'] ?? [];
                foreach (['BR', 'US', 'JP'] as $language) {
                    $title = $this->normalizeTitle((string) ($titles[$language] ?? ''));
                    if ($title !== '' && ($title === $target || $this->normalizeTitle($this->slugify($title)) === $target)) {
                        return $anime;
                    }
                }
            }

            $lastPage = max(1, (int) ($response['meta']['last_page'] ?? 1));
            $page++;
        } while ($page <= min($lastPage, 5));

        return null;
    }

    private function getJson(string $path, array $query = []): array
    {
        $query['v'] = self::API_VERSION;
        $client = new Client([
            'timeout' => 15,
            'connect_timeout' => 8,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'Mozilla/5.0 (Linux; Android 12) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36',
                'Origin' => self::SITE_URL,
                'Referer' => self::SITE_URL.'/',
            ],
        ]);

        $response = $client->request('GET', self::BASE_URL.$path, ['query' => $query]);
        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data) || !isset($data['data'])) {
            throw new \UnexpectedValueException('Resposta inválida da API AnimeFire.');
        }

        return $data;
    }

    private function normalizeTitle(string $value): string
    {
        $value = trim($value);
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        $value = strtolower($value);
        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
    }

    private function slugify(string $value): string
    {
        $value = trim($value);
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        $value = strtolower($value);
        return trim(preg_replace('/[^a-z0-9]+/', '-', $value) ?? '', '-');
    }

    public function isEmbed(): bool
    {
        return false;
    }

    public function hasAds(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'AnimeFire';
    }

    public function slug(): string
    {
        return 'anime-fire';
    }

    public function baseUrl(): string
    {
        return self::BASE_URL;
    }

    public function searchRequestMethod(): string
    {
        return 'GET';
    }

    public function getSearchEpisodeEndpoint(int $episode, int $season, string $slug): string
    {
        return self::BASE_URL.'/animes/pesquisar?q='.rawurlencode(str_replace('-', ' ', $slug));
    }

    public function canUsePrefix(): bool
    {
        return false;
    }

    public function canUseSuffix(): bool
    {
        return false;
    }

    public function mustSerializeEpisode(): bool
    {
        return false;
    }

    public function mustHandleResponse(): bool
    {
        return false;
    }

    public function responseHasError(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 400;
    }
}
