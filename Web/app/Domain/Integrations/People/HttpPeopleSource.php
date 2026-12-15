<?php

namespace App\Domain\Integrations\People;

/**
 * Colaboradores desde la API de personal (contrato de People). URL y token por
 * organización (PersonnelApiConfig) o, si no hay, del .env; sin ellos queda
 * deshabilitada.
 *
 * Contrato esperado: GET {url}/employees?page=N →
 * { data: [ {employee_number, first_name, last_name, ..., external_id} ], next_page_url: string|null }.
 */
final class HttpPeopleSource implements PeopleSource
{
    private const MAX_PAGES = 200;

    public function __construct(private readonly PersonnelApiConfig $config) {}

    public function name(): string
    {
        return 'people_api';
    }

    public function externalSource(): string
    {
        return 'people';
    }

    public function isAvailable(): bool
    {
        return $this->config->isConfigured();
    }

    public function records(): iterable
    {
        if (! $this->isAvailable()) {
            throw new PeopleSourceException('La API de personal no está configurada.');
        }

        $line = 0;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->config->get('employees', ['page' => $page]);

            if (! $response->successful()) {
                throw new PeopleSourceException('La API de personal respondió con estado '.$response->status().'.');
            }

            $data = $response->json('data');
            if (! is_array($data)) {
                throw new PeopleSourceException('Respuesta de la API de personal sin el arreglo «data».');
            }

            foreach ($data as $row) {
                if (is_array($row)) {
                    yield PersonRecord::fromArray(++$line, $row);
                }
            }

            if (! $response->json('next_page_url')) {
                break;
            }
        }
    }
}
