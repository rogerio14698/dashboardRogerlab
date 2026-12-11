@extends('layouts.app')

@section('content')
<main class="pagina paginaAutenticacion">
    <form method="POST" action="{{ route('password.email') }}" class="tarjetaFormulario formularioAutenticacion">
        @csrf
        <p class="etiquetaSuperior">Rogerlab</p>
        <h1>Recuperar contrasena</h1>
        <p class="textoSuave">Indica tu email y te enviaremos un enlace para elegir una contrasena nueva. El enlace caduca en {{ config('auth.passwords.users.expire') }} minutos.</p>
        @if (session('status'))
            <p class="estadoCorrecto">{{ session('status') }}</p>
        @endif
        <label class="campo" for="email">Email
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
        </label>
        @error('email') <p class="estadoPeligro">{{ $message }}</p> @enderror
        <button class="boton botonPrincipal" type="submit">Enviar enlace</button>
        <p class="textoSuave"><a href="{{ route('login') }}">Volver al acceso</a></p>
    </form>
</main>
@endsection
