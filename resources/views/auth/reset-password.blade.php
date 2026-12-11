@extends('layouts.app')

@section('content')
<main class="pagina paginaAutenticacion">
    <form method="POST" action="{{ route('password.update') }}" class="tarjetaFormulario formularioAutenticacion">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">
        <p class="etiquetaSuperior">Rogerlab</p>
        <h1>Nueva contrasena</h1>
        <p class="textoSuave">Elige una contrasena de al menos 12 caracteres.</p>
        <label class="campo" for="email">Email
            <input id="email" name="email" type="email" value="{{ old('email', $request->query('email')) }}" autocomplete="username" required>
        </label>
        @error('email') <p class="estadoPeligro">{{ $message }}</p> @enderror
        <label class="campo" for="password">Nueva contrasena
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required autofocus>
        </label>
        @error('password') <p class="estadoPeligro">{{ $message }}</p> @enderror
        <label class="campo" for="password_confirmation">Repite la contrasena
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required>
        </label>
        <button class="boton botonPrincipal" type="submit">Restablecer contrasena</button>
        <p class="textoSuave"><a href="{{ route('password.request') }}">Solicitar un enlace nuevo</a></p>
    </form>
</main>
@endsection
