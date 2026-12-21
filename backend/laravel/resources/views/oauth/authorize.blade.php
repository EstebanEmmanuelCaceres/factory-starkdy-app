<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Autorizar conexión — ERP Stark Dy (MCP)</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: #0f172a;
            color: #e2e8f0;
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            padding: 2rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.35);
        }
        h1 { margin: 0 0 0.5rem; font-size: 1.25rem; color: #f8fafc; }
        p { margin: 0 0 1rem; font-size: 0.92rem; color: #cbd5e1; line-height: 1.45; }
        .scopes {
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 0.85rem 1rem;
            margin: 1rem 0 1.5rem;
        }
        .scopes strong { display: block; font-size: 0.82rem; color: #94a3b8; margin-bottom: 0.5rem; text-transform: uppercase; letter-spacing: 0.04em; }
        .scopes ul { margin: 0; padding-left: 1.2rem; font-size: 0.9rem; color: #e2e8f0; }
        .actions { display: flex; gap: 0.75rem; }
        .actions form { flex: 1; }
        button {
            width: 100%;
            padding: 0.72rem;
            border: 0;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.92rem;
            cursor: pointer;
        }
        .btn-approve { background: #16a34a; color: #fff; }
        .btn-approve:hover { background: #15803d; }
        .btn-deny { background: #334155; color: #e2e8f0; }
        .btn-deny:hover { background: #475569; }
        .user-info {
            margin-top: 1.25rem;
            padding-top: 1rem;
            border-top: 1px solid #334155;
            font-size: 0.82rem;
            color: #94a3b8;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .link-btn {
            background: none;
            border: 0;
            color: #38bdf8;
            cursor: pointer;
            padding: 0;
            width: auto;
            font-size: 0.82rem;
            font-weight: 500;
        }
    </style>
</head>
<body>
    <main class="card">
        <h1>Autorizar acceso al ERP</h1>
        <p>
            <strong>{{ $client->name }}</strong> solicita permiso para conectarse a tu cuenta del ERP Stark Dy.
        </p>

        <div class="scopes">
            <strong>Permisos solicitados</strong>
            <ul>
                @forelse ($scopes as $scope)
                    <li>{{ $scope->description }}</li>
                @empty
                    <li>Consultar el ERP en modo solo lectura (pedidos, producción, saldos y stock).</li>
                @endforelse
            </ul>
        </div>

        <div class="actions">
            <form method="POST" action="{{ route('passport.authorizations.deny') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit" class="btn-deny">Cancelar</button>
            </form>

            <form method="POST" action="{{ route('passport.authorizations.approve') }}">
                @csrf
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit" class="btn-approve">Autorizar</button>
            </form>
        </div>

        <div class="user-info">
            <span>Sesión: {{ $user->email }}</span>
            <form method="POST" action="{{ route('oauth.logout') }}">
                @csrf
                <button type="submit" class="link-btn">Cambiar cuenta</button>
            </form>
        </div>
    </main>
</body>
</html>
