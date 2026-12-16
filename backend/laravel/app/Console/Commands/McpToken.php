<?php

namespace App\Console\Commands;

use App\Mcp\Support\TokenMcp;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

class McpToken extends Command
{
    private const DIAS_MAXIMO = 365;

    protected $signature = 'mcp:token
        {accion : crear, listar o revocar}
        {valor? : email del administrador (crear) o id del token (revocar)}
        {--dias=180 : días de validez, hasta 365}
        {--nombre=claude : nombre para reconocer el token}';

    protected $description = 'Administra los tokens de solo lectura del conector MCP para Claude';

    public function handle(): int
    {
        return match ($this->argument('accion')) {
            'crear' => $this->crear(),
            'listar' => $this->listar(),
            'revocar' => $this->revocar(),
            default => $this->fallar('Acción desconocida: usá crear, listar o revocar.'),
        };
    }

    private function crear(): int
    {
        $usuario = User::where('email', (string) $this->argument('valor'))->first();
        if (! $usuario || ! $usuario->isAdmin()) {
            return $this->fallar('Indicá el email de un usuario administrador.');
        }
        $dias = filter_var($this->option('dias'), FILTER_VALIDATE_INT);
        if ($dias === false || $dias < 1 || $dias > self::DIAS_MAXIMO) {
            return $this->fallar('--dias tiene que ser un número entre 1 y ' . self::DIAS_MAXIMO . '.');
        }

        $nuevo = $usuario->createToken('mcp-' . $this->option('nombre'), [TokenMcp::PERMISO], now()->addDays($dias));
        $token = $nuevo->accessToken;

        $this->info("Token #{$token->id}, válido hasta el {$token->expires_at->toDateString()}. Se muestra una sola vez:");
        $this->line($nuevo->plainTextToken);

        return self::SUCCESS;
    }

    private function listar(): int
    {
        $this->table(
            ['Id', 'Nombre', 'Usuario', 'Vence', 'Último uso'],
            $this->tokens()->map(fn(PersonalAccessToken $t) => [
                $t->id, $t->name, $t->tokenable?->email, $t->expires_at, $t->last_used_at ?? 'nunca',
            ])
        );

        return self::SUCCESS;
    }

    private function revocar(): int
    {
        // Solo entre los del MCP, para no cerrarle la sesión a nadie por un id equivocado
        $token = $this->tokens()->firstWhere('id', (int) $this->argument('valor'));
        if (! $token) {
            return $this->fallar('No hay ningún token MCP con ese id (ver: php artisan mcp:token listar).');
        }
        $token->delete();
        $this->info("Token #{$token->id} revocado.");

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, PersonalAccessToken>
     */
    private function tokens(): Collection
    {
        return PersonalAccessToken::with('tokenable')->where('name', 'like', 'mcp-%')->orderBy('id')->get()
            ->filter(fn(PersonalAccessToken $t) => TokenMcp::es($t))
            ->values();
    }

    private function fallar(string $mensaje): int
    {
        $this->error($mensaje);

        return self::FAILURE;
    }
}
