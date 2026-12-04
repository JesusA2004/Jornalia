<?php

namespace App\Domain\Integrations\People;

/**
 * Catálogos opcionales de People para la asignación (ficha 03 de RH): áreas y
 * grupos. Si People aún no publica un recurso, la fuente devuelve una lista
 * vacía y el sincronizador conserva los registros locales.
 */
interface PeopleCatalogSource
{
    /**
     * @return iterable<array<string, mixed>> {id, code, name, department_id?, active?}
     *
     * @throws PeopleSourceException
     */
    public function areas(): iterable;

    /**
     * @return iterable<array<string, mixed>> {id, code, name, active?}
     *
     * @throws PeopleSourceException
     */
    public function groups(): iterable;
}
