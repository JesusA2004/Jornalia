<?php

namespace App\Domain\Integrations\People;

/**
 * Incidencias aprobadas desde la API de personal (contrato de People). URL y
 * token por organización o del .env. Sin credenciales queda «Sin configurar»:
 * nunca simula una conexión productiva.
 *
 * Contrato esperado: GET {url}/incidences?status=approved&since=YYYY-MM-DD&page=N
 * → { data: [...], next_page_url: string|null }.
 */
final class HttpPeopleIncidenceSource implements PeopleIncidenceSource
{
    private const MAX_PAGES = 200;

    public function __construct(private readonly PersonnelApiConfig $config) {}

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function approvedSince(?string $since): iterable
    {
        if (! $this->isConfigured()) {
            throw new PeopleSourceException('La API de personal no está configurada.');
        }

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->config->get('incidences', array_filter(['status' => 'approved', 'since' => $since, 'page' => $page]));

            if (! $response->successful()) {
                throw new PeopleSourceException('La API de personal respondió con estado '.$response->status().'.');
            }

            $data = $response->json('data');
            if (! is_array($data)) {
                throw new PeopleSourceException('Respuesta de la API de personal sin el arreglo «data».');
            }

            foreach ($data as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }

            if (! $response->json('next_page_url')) {
                break;
            }
        }
    }
}
