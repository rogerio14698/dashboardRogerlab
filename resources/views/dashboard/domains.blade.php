@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <h2>Dominios y Subdominios (Cloudflare)</h2>
            @if (session('success'))
                <p class="estadoCorrecto" role="status">{{ session('success') }}</p>
            @endif
            @if (session('error'))
                <p class="estadoPeligro" role="alert">{{ session('error') }}</p>
            @endif
            @if ($error)
                <p class="estadoPeligro" role="alert">{{ $error }}</p>
            @endif
            @if ($errors->any())
                <div class="estadoPeligro" role="alert">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            @if (count($zones) > 1)
                <form method="GET" action="{{ route('domains.index') }}" class="campo">
                    <label>Zona
                        <select name="zone" data-auto-submit>
                            @foreach ($zones as $option)
                                <option value="{{ $option }}" @selected($option === $zone)>{{ $option }}</option>
                            @endforeach
                        </select>
                    </label>
                    <noscript><button class="boton" type="submit">Cambiar</button></noscript>
                </form>
            @endif

            <div class="envolturaTabla">
                <table>
                    <thead>
                        <tr>
                            <th>Nombre / Subdominio</th>
                            <th>Tipo</th>
                            <th>Destino / IP</th>
                            <th>TTL</th>
                            <th>Proxy Cloudflare</th>
                            @can('cloudflare.manage')
                                <th>Acciones</th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($dominios as $domain)
                            <tr>
                                <td><strong>{{ $domain['name'] }}</strong></td>
                                <td>{{ $domain['type'] }}</td>
                                <td><code>{{ $domain['priority'] !== null ? $domain['priority'].' ' : '' }}{{ $domain['content'] }}</code></td>
                                <td>{{ $domain['ttl'] === 1 ? 'Auto' : $domain['ttl'] }}</td>
                                <td class="{{ $domain['proxied'] ? 'estadoCorrecto' : 'textoSuave' }}">
                                    {{ $domain['proxied'] ? 'Proxied (Nube)' : 'Solo DNS' }}</td>
                                @can('cloudflare.manage')
                                    <td>
                                        @if (in_array($domain['type'], $types, true))
                                            <a class="boton" href="{{ route('domains.edit', [$domain['id'], 'zone' => $zone]) }}">Editar</a>
                                        @else
                                            <small class="textoSuave">Solo lectura</small>
                                        @endif
                                        <a class="boton" href="{{ route('domains.confirm-delete', [$domain['id'], 'zone' => $zone]) }}">Eliminar</a>
                                    </td>
                                @endcan
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="textoSuave">{{ $error ? 'No se han podido cargar los registros.' : 'No hay registros DNS disponibles.' }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($pagination['total_pages'] > 1)
                <p class="textoSuave">
                    Página {{ $pagination['page'] }} de {{ $pagination['total_pages'] }} ({{ $pagination['total_count'] }} registros)
                    @if ($pagination['page'] > 1)
                        <a href="{{ route('domains.index', ['zone' => $zone, 'page' => $pagination['page'] - 1]) }}">Anterior</a>
                    @endif
                    @if ($pagination['page'] < $pagination['total_pages'])
                        <a href="{{ route('domains.index', ['zone' => $zone, 'page' => $pagination['page'] + 1]) }}">Siguiente</a>
                    @endif
                </p>
            @endif

            @can('cloudflare.manage')
                @if (! $error && $zone)
                    <section class="panel" style="margin-top: 1.5rem">
                        <h3>Crear registro</h3>
                        <form method="POST" action="{{ route('domains.store') }}">
                            @csrf
                            <input type="hidden" name="zone" value="{{ $zone }}">
                            @include('dashboard.partials.dns-fields', ['record' => null])
                            <button class="boton botonPrincipal" type="submit">Crear registro</button>
                        </form>
                    </section>
                @endif
            @endcan
        </main>
    </div>
@endsection
