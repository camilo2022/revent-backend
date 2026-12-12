<?php

namespace App\Services\Siigo\AccountPayable;

use Illuminate\Support\Facades\File;

/**
 * Archivos privados con la última copia de cuentas por pagar: uno por consulta (JSON comprimido).
 * Cada archivo se arma aparte y se reemplaza de un solo golpe: si algo falla a mitad, queda el anterior.
 */
class AccountPayableCopyStore
{
    public function has(string $name): bool
    {
        return is_file($this->path($name));
    }

    /** @return array{saved_at:string, data:mixed}|null null si no hay copia o no se puede leer */
    public function get(string $name): ?array
    {
        if (!$this->has($name)) {
            return null;
        }

        $json = @gzdecode((string) @file_get_contents($this->path($name)));
        $copy = $json ? json_decode($json, true) : null;

        return isset($copy['saved_at']) && array_key_exists('data', $copy) ? $copy : null;
    }

    public function put(string $name, mixed $data): void
    {
        $json = json_encode(
            ['saved_at' => now()->toDateTimeString(), 'data' => $data],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );

        File::ensureDirectoryExists(config('siigo.account_payable_copy.path'));

        $path = $this->path($name);
        $temporary = $path . '.' . uniqid('', true) . '.tmp';
        $contents = gzencode($json);

        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
                throw new \RuntimeException("No se pudo guardar la copia {$name}.");
            }
        } finally {
            if (is_file($temporary)) {
                File::delete($temporary);
            }
        }
    }

    private function path(string $name): string
    {
        return config('siigo.account_payable_copy.path') . DIRECTORY_SEPARATOR . $name . '.json.gz';
    }
}
