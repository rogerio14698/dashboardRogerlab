@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <h2>Eliminar registro DNS</h2>
            @if (session('error'))
                <p class="estadoPeligro" role="alert">{{ session('error') }}</p>
            @endif
            @if ($errors->any())
                <div class="estadoPeligro" role="alert">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <section class="panel">
                <div class="listaDatos">
                    <div class="filaDatos"><span>Nombre</span><strong>{{ $record['name'] }}</strong></div>
                    <div class="filaDatos"><span>Tipo</span><span>{{ $record['type'] }}</span></div>
                    <div class="filaDatos"><span>Contenido</span><code>{{ $record['content'] }}</code></div>
                    <div class="filaDatos"><span>Proxy</span><span>{{ $record['proxied'] ? 'Sí' : 'No' }}</span></div>
                </div>
                <p class="estadoPeligro">Esta acción elimina el registro de Cloudflare y puede dejar el dominio sin servicio. No se puede deshacer desde el panel.</p>
                <form method="POST" action="{{ route('domains.destroy', $record['id']) }}">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="zone" value="{{ $zone }}">
                    <label class="campo">Para eliminar, escribe el nombre exacto del registro (<code>{{ $record['name'] }}</code>)
                        <input name="confirm_name" autocomplete="off" required>
                    </label>
                    <button class="boton botonPrincipal" type="submit">Eliminar registro</button>
                    <a class="boton" href="{{ route('domains.index', ['zone' => $zone]) }}">Cancelar</a>
                </form>
            </section>
        </main>
    </div>
@endsection