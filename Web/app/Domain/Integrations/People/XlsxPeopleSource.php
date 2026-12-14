<?php

namespace App\Domain\Integrations\People;

use OpenSpout\Reader\XLSX\Reader;

/**
 * Lee un archivo Excel (.xlsx) con los mismos encabezados que {@see CsvPeopleSource}
 * (acepta nombres en español o inglés). Columnas mínimas: numero_empleado, nombre,
 * apellido_paterno, fecha_ingreso. Sólo se lee la primera hoja.
 */
final class XlsxPeopleSource implements PeopleSource
{
    public function __construct(private readonly string $path) {}

    public function name(): string
    {
        // Misma corrida que la carga manual por CSV (integration_runs.source).
        return 'csv';
    }

    public function externalSource(): string
    {
        return 'people';
    }

    public function isAvailable(): bool
    {
        return is_readable($this->path);
    }

    public function records(): iterable
    {
        $reader = new Reader();
        try {
            $reader->open($this->path);
        } catch (\Throwable) {
            throw new PeopleSourceException('No se pudo leer el archivo Excel.');
        }

        try {
            /** @var array<int, string|null>|null $map */
            $map = null;
            $count = 0;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $line => $row) {
                    $raw = $row->toArray();
                    $cells = array_map(fn ($c) => $this->cellToString($c), $raw);

                    if ($map === null) {
                        if (trim(implode('', $cells)) === '') {
                            continue; // ignora filas vacías antes del encabezado
                        }
                        $headers = array_map(fn (string $h) => $this->normalizeHeader($h), $cells);
                        $map = $this->mapHeaders($headers);
                        foreach (['employee_number', 'first_name', 'last_name', 'starts_on'] as $required) {
                            if (! in_array($required, $map, true)) {
                                throw new PeopleSourceException('Falta la columna obligatoria «'.CsvPeopleSource::ALIASES[$required][0].'».');
                            }
                        }

                        continue;
                    }

                    if (trim(implode('', $cells)) === '') {
                        continue; // fila vacía
                    }
                    if (++$count > CsvPeopleSource::MAX_ROWS) {
                        throw new PeopleSourceException('El archivo supera el máximo de '.CsvPeopleSource::MAX_ROWS.' filas.');
                    }

                    $assoc = [];
                    foreach ($map as $index => $key) {
                        if ($key === null) {
                            continue;
                        }
                        $value = $raw[$index] ?? null;
                        $assoc[$key] = in_array($key, ['birth_date', 'starts_on'], true)
                            ? $this->dateCellToString($value)
                            : $this->cellToString($value);
                    }
                    yield PersonRecord::fromArray(is_int($line) ? $line : $count + 1, $assoc);
                }

                break; // sólo la primera hoja
            }

            if ($map === null) {
                throw new PeopleSourceException('El archivo está vacío.');
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * Convierte el valor de una celda a texto: las fechas de Excel llegan como
     * DateTime y los números como float; se normalizan para la validación.
     */
    private function cellToString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value)) {
            return $value === (float) (int) $value ? (string) (int) $value : (string) $value;
        }

        return trim((string) $value);
    }

    /**
     * Normaliza una celda de fecha. Excel guarda las fechas como DateTime (si la
     * celda tiene formato de fecha) o como número de serie; ambos se convierten a
     * «AAAA-MM-DD». El texto se deja como viene para que lo interprete el validador.
     */
    private function dateCellToString(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value) || is_float($value)) {
            $serial = (int) round((float) $value);
            if ($serial > 0 && $serial < 2958466) { // antes del año 9999
                $base = new \DateTimeImmutable('1899-12-30'); // base de Excel (corrige el bug de 1900)

                return $base->modify("+{$serial} days")->format('Y-m-d');
            }
        }

        return $this->cellToString($value);
    }

    /**
     * @param  list<string>  $headers
     * @return array<int, string|null>
     */
    private function mapHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $i => $header) {
            $map[$i] = null;
            foreach (CsvPeopleSource::ALIASES as $key => $aliases) {
                if (in_array($header, $aliases, true)) {
                    $map[$i] = $key;
                    break;
                }
            }
        }

        return $map;
    }

    private function normalizeHeader(string $header): string
    {
        $header = mb_strtolower(trim($header));
        $header = strtr($header, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u', '.' => '', 'º' => '', '°' => '']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $header), '_');
    }
}
