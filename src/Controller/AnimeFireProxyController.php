<?php

namespace App\\Controller;

use GuzzleHttp\\Client;
use GuzzleHttp\\Exception\\GuzzleException;
use Symfony\\Component\\HttpFoundation\\JsonResponse;
use Symfony\\Component\\HttpFoundation\\Request;
use Symfony\\Component\\Routing\\Attribute\\Route;

final class AnimeFireProxyController
{
    private const API_BASE = 'https://api.animefire.one';
    private const SITE_BASE = 'https://animefire.one';

    #[Route('/animefire/animes/pesquisar', name: 'animefire_search', methods: ['GET', 'OPTIONS'])]
    public function search(Request $request): JsonResponse
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->json([], 204);
        }

        $query = trim((string) $request->query->get('q', ''));
        $page = (int) $request->query->get('page', 1);
        if ($query === '' || mb_strlen($query) > 120 || $page < 1 || $page > 10) {
            return $this->json(['error' => true, 'message' => 'Parâmetros de pesquisa inválidos.'], 400);
        }

        return $this->proxy('/animes/pesquisar', ['q' => $query, 'page' => $page]);
    }

    #[Route('/animefire/anime/{id}', name: 'animefire_details', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET', 'OPTIONS'])]
    public function anime(string $id, Request $request): JsonResponse
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->json([], 204);
        }

        return $this->proxy('/anime/' . rawurlencode($id));
    }

    #[Route('/animefire/episode/{id}', name: 'animefire_episode', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET', 'OPTIONS'])]
    public function episode(string $id, Request $request): JsonResponse
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->json([], 204);
        }

        return $this->proxy('/episode/' . rawurlencode($id));
    }

    private function proxy(string $path, array $query = []): JsonResponse
    {
        try {
            $client = new Client([
                'timeout' => 18,
                'connect_timeout' => 8,
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Mozilla/5.0 (compatible; TomatoTV/1.0.7)',
                    'Origin' => self::SITE_BASE,
                    'Referer' => self::SITE_BASE . '/',
                ],
            ]);

            $response = $client->request('GET', self::API_BASE . $path, ['query' => $query]);
            $payload = json_decode((string) $response->getBody(), true);
            if (!is_array($payload)) {
                return $this->json(['error' => true, 'message' => 'O AnimeFire retornou JSON inválido.'], 502);
            }

            return $this->json($payload, $response->getStatusCode());
        } catch (\\Throwable $exception) {
            error_log('[AnimeFireProxy] ' . $exception::class . ': ' . $exception->getMessage());
            return $this->json(['error' => true, 'message' => 'Não foi possível consultar o AnimeFire.'], 502);
        }
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return new JsonResponse($payload, $status, [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => 'Accept, Content-Type',
            'Cache-Control' => 'no-store',
        ]);
    }
}
