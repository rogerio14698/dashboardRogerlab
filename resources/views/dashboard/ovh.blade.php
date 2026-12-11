@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <p class="etiquetaSuperior">Infraestructura</p>
            <h2>OVHcloud</h2>
            <p class="textoSuave">Consulta de tus VPS y servicios contratados. Esta pantalla no contrata ni cancela servicios, y no gestiona DNS (los DNS se gestionan en Cloudflare).</p>

            @if (session('success'))
                <p class="estadoCorrecto" role="status">{{ session('success') }}</p>
            @endif
            @if (session('error'))
                <p class="estadoPeligro" role="alert">{{ session('error') }}</p>
            @endif
            @if ($error)
                <p class="estadoPeligro" role="alert">{{ $error }}</p>
            @endif

            @foreach ($vps as $server)
                <section class="panel" style="margin-top: 1.5rem">
                    <h3>{{ $server['display_name'] ?: $server['name'] }} <small class="textoSuave">{{ $server['name'] }}</small></h3>
                    <div class="listaDatos">
                        <div class="filaDatos"><span>Estado</span><span class="{{ $server['state'] === 'running' ? 'estadoCorrecto' : 'estadoPeligro' }}">{{ $server['state'] ?? 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>Modelo</span><span>{{ $server['model'] ?? 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>vCores</span><span>{{ $server['vcore'] ?? 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>Memoria</span><span>{{ isset($server['memory_mb']) ? $server['memory_mb'].' MB' : 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>Disco</span><span>{{ isset($server['disk_gb']) ? $server['disk_gb'].' GB' : 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>Zona</span><span>{{ $server['zone'] ?? 'No disponible' }}</span></div>
                        <div class="filaDatos"><span>Servicio</span><span>{{ $server['status'] ?? 'No disponible' }} · caduca {{ $server['expiration'] ?? 'No disponible' }}</span></div>
                    </div>

                    @can('ovh.manage')
                        <form method="POST" action="{{ route('ovh.vps.reboot', $server['name']) }}" style="margin-top: 1rem" data-confirm-delete
                            data-confirm-message="Vas a REINICIAR el VPS {{ $server['name'] }}. Todos los servicios del servidor se interrumpirán durante unos minutos. ¿Continuar?">
                            @csrf
                            <label class="campo">Para reiniciar, escribe el nombre del VPS (<code>{{ $server['name'] }}</code>)
                                <input name="confirm_name" autocomplete="off" required>
                            </label>
                            <p class="textoSuave">El reinicio interrumpe todos los servicios del servidor durante unos minutos.</p>
                            <button class="boton" type="submit">Reiniciar VPS</button>
                        </form>
                    @endcan
                </section>
            @endforeach

            @if ($services !== [])
                <section class="panel" style="margin-top: 1.5rem">
                    <h3>Servicios contratados</h3>
                    <div class="listaDatos">
                        @foreach ($services as $service)
                            <div class="filaDatos">
                                <span>{{ $service['name'] ?? 'Servicio '.$service['id'] }} <small class="textoSuave">{{ $service['product'] ?? '' }}</small></span>
                                <span>{{ $service['state'] ?? 'No disponible' }} · caduca {{ $service['expiration'] ?? 'No disponible' }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </main>
    </div>
@endsection
