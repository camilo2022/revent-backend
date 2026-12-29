<?php

namespace App\Exports\Contracts;

/**
 * Exporte que se escribe en streaming (fila a fila a disco, sin armar el libro en memoria).
 *
 * Cada hoja debe ofrecer title(), headings(), generator() y columnFormats() (letra de columna => formato de número).
 * Ver App\Exports\Support\XlsxStreamWriter.
 */
interface StreamsXlsx
{
    /** @return array<int,object> hojas, en el orden en que se escriben */
    public function streamSheets(): array;
}
