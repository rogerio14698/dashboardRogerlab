@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <h2>Editar registro DNS</h2>
            @if ($errors->any())
                <div class="estadoPeligro" role="alert">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <section class="panel">
                <form method="POST" action="{{ route('domains.update', $record['id']) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="zone" value="{{ $zone }}">
                    @include('dashboard.partials.dns-fields')
                    <button class="boton botonPrincipal" type="submit">Guardar cambios</button>
                    <a class="boton" href="{{ route('domains.index', ['zone' => $zone]) }}">Cancelar</a>
                </form>
            </section>
        </main>
    </div>
@endsection
