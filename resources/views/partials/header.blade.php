<header class="encabezadoSitio">
    <div class="encabezadoSitioInterior">
        <div class="marca">
            <p class="marcaEtiqueta">Rogerlab |</p>
            <h1 class="marcaTitulo">Dashboard del servidor</h1>
        </div>
        <nav class="navegacionSitio" aria-label="Navegacion principal">
            <a class="enlaceNavegacion" href="{{ route('dashboard') }}">Inicio</a>
            <details>
                <summary>Servidores y Redes</summary>
                <div class="menuNavegacion">
                    @can('cloudflare.view')<a href="{{ route('domains.index') }}">Domains</a>@endcan
                    @can('ovh.view')<a href="{{ route('ovh.index') }}">OVHcloud</a>@endcan
                    @can('database.view')<a href="{{ route('database.index') }}">Database</a>@endcan
                    @can('docker.view')<a href="{{ route('monitoring.docker') }}">Containers</a>@endcan
                    @can('monitoring.view')<a href="{{ route('monitoring.system-metrics') }}">System metrics</a>@endcan
                    @can('monitoring.view')<a href="{{ route('monitoring.uptime') }}">Uptime</a>@endcan
                    @can('monitoring.view')<a href="{{ route('metrics') }}">Metricas</a>@endcan
                    @can('backup.view')<a href="{{ route('backup') }}">Backup</a>@endcan
                </div>
            </details>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="site-nav__link" type="submit">Cerrar sesion</button>
            </form>
        </nav>
    </div>
</header>
