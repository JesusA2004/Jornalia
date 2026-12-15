<?php

namespace App\Domain\Integrations\People;

/**
 * Estructura y bajas desde la API de personal (contrato de People). URL y
 * token por organización o del .env. Sin credenciales queda «Sin configurar»:
 * nunca simula una conexión productiva.
 */
final class HttpPeopleStructureSource implements PeopleCatalogSource, PeopleStructureSource
{
    private const MAX_PAGES = 200;

    public function __construct(private readonly PersonnelApiConfig $config) {}

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function departments(): iterable
    {
        return $this->paginate('departments');
    }

    public function positions(): iterable
    {
        return $this->paginate('positions');
    }

    public function branches(): iterable
    {
        return $this->paginate('branches');
    }

    public function terminations(?string $since): iterable
    {
        return $this->paginate('terminations', array_filter(['since' => $since]));
    }

    /** Recurso opcional: si la API no lo publica (404 o sin «data»), queda vacío. */
    public function areas(): iterable
    {
        return $this->paginate('areas', optional: true);
    }

    /** Recurso opcional: si la API no lo publica (404 o sin «data»), queda vacío. */
    public function groups(): iterable
    {
        return $this->paginate('groups', optional: true);
    }

    /**
     * @param  array<string, string>  $query
     * @return \Generator<int, array<string, mixed>>
     */
    private function paginate(string $resource, array $query = [], bool $optional = false): \Generator
    {
        if (! $this->isConfigured()) {
            throw new PeopleSourceException('La API de personal no está configurada.');
        }

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->config->get($resource, $query + ['page' => $page]);
            if ($optional && $response->status() === 404) {
                return;
            }
            if (! $response->successful()) {
                throw new PeopleSourceException("La API de personal respondió con estado {$response->status()} en {$resource}.");
            }
            $data = $response->json('data');
            if ($optional && ! is_array($data)) {
                return;
            }
            if (! is_array($data)) {
                throw new PeopleSourceException("Respuesta de la API de personal sin el arreglo «data» en {$resource}.");
            }
            foreach ($data as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }
            if (! $response->json('next_page_url')) {
                return;
            }
        }
    }
}
