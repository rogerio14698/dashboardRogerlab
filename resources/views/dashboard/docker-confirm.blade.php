@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <p class="etiquetaSuperior">Docker</p>
            <h2>Confirmar: {{ $label }} contenedor</h2>

            <section class="panel" style="margin-top: 1.5rem">
                <div class="listaDatos">
                    <div class="filaDatos"><span>Nombre</span><strong>{{ $container['name'] }}</strong></div>
                    <div class="filaDatos"><span>Imagen</span><span>{{ $container['image'] }}</span></div>
                    <div class="filaDatos"><span>Identificador</span><code>{{ substr($container['id'], 0, 12) }}</code></div>
                    <div class="filaDatos"><span>Estado actual</span><span>{{ $container['state'] }} · {{ $container['status'] }}</span></div>
                </div>

                @if ($protectionUnset)
                    <p class="estadoPeligro" role="alert">Aviso: <code>DOCKER_PROTECTED_CONTAINERS</code> está vacío; no hay protección explícita por nombre.</p>
                @endif
                @if ($protected)
                    <p class="estadoPeligro" role="alert">Este contenedor está protegido: no se puede {{ $label }} desde el panel.</p>
                @else
                    <form method="POST" action="{{ route('docker.container.action', [$container['id'], $action]) }}" style="margin-top: 1rem">
                        @csrf
                        <input type="hidden" name="confirm" value="1">
                        <p class="textoSuave">Se pedirá a Docker {{ $label }} este contenedor. Los servicios que dependan de él pueden interrumpirse.</p>
                        <button class="boton botonPrincipal" type="submit">Sí, {{ $label }}</button>
                        <a class="boton" href="{{ route('monitoring.docker') }}">Cancelar</a>
                    </form>
                @endif
            </section>
        </main>
    </div>
@endsection
