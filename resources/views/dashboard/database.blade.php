@extends('layouts.app')

@section('content')
    <div class="pagina">
        @include('partials.header')
        <main class="paginaContenido">
            <div class="rejillaBaseDatos">
                <aside class="panel barraLateralBaseDatos">
                    <form method="GET" action="{{ route('database.index') }}">
                        <label class="campo" for="database">Base de datos
                            <select id="database" name="database" onchange="this.form.submit()">
                                <option value="">Selecciona una base</option>
                                @foreach ($databases as $name)
                                    <option value="{{ $name }}" @selected($database === $name)>
                                        {{ $name }}
                                    </option>
                                @endforeach
                            </select>
                        </label>
                    </form>
                    <h2 class="etiquetaSuperior">Tablas</h2>
                    <div class="listaTablas">
                        @foreach ($tables as $name)
                            <a class="{{ $table === $name ? 'activo' : '' }}"
                                href="{{ route('database.index', ['database' => $database, 'table' => $name]) }}">
                                {{ $name }}
                            </a>
                        @endforeach
                        @if ($database && count($tables) === 0)
                            <p class="textoSuave">No hay tablas.</p>
                        @endif
                    </div>
                </aside>

                <section>
                    @if (session('success'))
                        <p class="estadoCorrecto" role="status">{{ session('success') }}</p>
                    @endif
                    @if (session('error'))
                        <p class="estadoPeligro" role="alert">{{ session('error') }}</p>
                    @endif
                    <div class="barraHerramientasBaseDatos">
                        <div>
                            <p class="etiquetaSuperior">Explorador DB</p>
                            <h2>{{ $table ?: 'Selecciona una tabla' }}</h2>
                        </div>
                        @if ($table && $primaryKey)
                            <a class="boton botonPrincipal" href="#new-record">Nuevo registro</a>
                        @endif
                    </div>

                    @if ($table)
                        <form method="GET" action="{{ route('database.index') }}" class="barraHerramientasBaseDatos"
                            style="margin-top: 1.5rem">
                            <input type="hidden" name="database" value="{{ $database }}"><input type="hidden"
                                name="table" value="{{ $table }}">
                            @if (request()->filled('per_page'))
                                <input type="hidden" name="per_page" value="{{ request()->integer('per_page') }}">
                            @endif
                            <label class="campo" style="flex: 1">Buscar en las columnas de texto<input name="search"
                                    value="{{ $pagination['term'] ?? '' }}" placeholder="Buscar..." maxlength="100"></label>
                            <button class="boton" type="submit">Buscar</button>
                            @if (! empty($pagination['term']))
                                <a class="boton" href="{{ route('database.index', ['database' => $database, 'table' => $table]) }}">Limpiar</a>
                            @endif
                        </form>
                        @if ($loadError)
                            <p class="estadoPeligro" role="alert" style="margin-top: 1rem">{{ $loadError }}</p>
                        @endif
                        @if ($pagination && ! $pagination['searchable'])
                            <p class="estadoPeligro" role="status" style="margin-top: 1rem">Esta tabla no tiene columnas de texto en las que buscar.</p>
                        @endif
                        @unless ($primaryKey)
                            <p class="estadoPeligro" role="status" style="margin-top: 1rem">Tabla de solo lectura: no tiene una clave primaria de una sola columna, así que no se permiten inserciones, ediciones ni eliminaciones desde el panel.</p>
                        @endunless
                        <div class="envolturaTabla" style="margin-top: 1rem">
                            <table class="tablaBaseDatos">
                                <thead>
                                    <tr>
                                        @foreach ($columns as $column)
                                            <th>{{ $column['name'] }} <small>{{ $column['type'] }}</small></th>
                                        @endforeach
                                        <th>Acciones</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($rows as $index => $row)
                                        <tr>
                                            @foreach ($columns as $column)
                                                @php $cell = $cells[$index][$column['name']]; @endphp
                                                <td>
                                                    @if ($cell['kind'] === 'null')
                                                        <em class="textoSuave">NULL</em>
                                                    @elseif ($cell['kind'] === 'empty')
                                                        <em class="textoSuave">(cadena vacía)</em>
                                                    @elseif ($cell['kind'] === 'binary')
                                                        <em class="textoSuave">[binario · {{ $cell['text'] }}]</em>
                                                    @else
                                                        {{ $cell['text'] }}@if ($cell['truncated'])<em class="textoSuave"> … (recortado)</em>@endif
                                                    @endif
                                                </td>
                                            @endforeach
                                            <td>
                                                @if ($primaryKey && $canIdentify)
                                                    @php
                                                        $locked = collect($columns)->pluck('name')->filter(fn ($name) => $cells[$index][$name]['locked'])->values()->all();
                                                    @endphp
                                                    <details>
                                                        <summary class="boton">Editar</summary>
                                                        @include('partials.record-form', [
                                                            'editing' => true,
                                                            'row' => $row,
                                                            'formId' => 'edit-' . md5((string) $row[$primaryKey]),
                                                            'primaryKey' => $primaryKey,
                                                            'locked' => $locked,
                                                        ])
                                                    </details>
                                                    <form method="POST" action="{{ route('database.destroy') }}"
                                                        style="margin-top: .5rem" data-confirm-delete
                                                        data-database="{{ $database }}" data-table="{{ $table }}"
                                                        data-key="{{ $primaryKey }}" data-value="{{ $row[$primaryKey] }}">
                                                        @csrf @method('DELETE')
                                                        <input type="hidden" name="database"
                                                            value="{{ $database }}"><input type="hidden"
                                                            name="table" value="{{ $table }}"><input
                                                            type="hidden" name="primary_value"
                                                            value="{{ $row[$primaryKey] }}">
                                                        <button class="boton" type="submit"
                                                            aria-label="Eliminar el registro {{ $primaryKey }} = {{ $row[$primaryKey] }} de {{ $table }}">Eliminar</button>
                                                    </form>
                                                @elseif ($primaryKey)
                                                    <span class="textoSuave">Registro no identificable</span>
                                                @else
                                                    <span class="textoSuave">Solo lectura</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="{{ count($columns) + 1 }}" class="textoSuave">
                                                @if ($loadError)
                                                    No se han podido cargar los registros.
                                                @elseif (! empty($pagination['term']))
                                                    Sin resultados para la búsqueda.
                                                @elseif (($pagination['page'] ?? 1) > 1)
                                                    No hay registros en esta página.
                                                @else
                                                    La tabla está vacía.
                                                @endif
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        @if ($pagination && ($pagination['page'] > 1 || $pagination['hasMore']))
                            @php
                                $pageLink = fn (int $page) => route('database.index', array_filter([
                                    'database' => $database,
                                    'table' => $table,
                                    'search' => $pagination['term'],
                                    'per_page' => request()->filled('per_page') ? request()->integer('per_page') : null,
                                    'page' => $page > 1 ? $page : null,
                                ], fn ($value) => $value !== null));
                            @endphp
                            <div class="barraHerramientasBaseDatos" style="margin-top: 1rem">
                                <span class="textoSuave">Página {{ $pagination['page'] }} · {{ $pagination['perPage'] }} por página</span>
                                <span>
                                    @if ($pagination['page'] > 1)
                                        <a class="boton" href="{{ $pageLink(1) }}">Primera</a>
                                        <a class="boton" href="{{ $pageLink($pagination['page'] - 1) }}">Anterior</a>
                                    @endif
                                    @if ($pagination['hasMore'])
                                        <a class="boton" href="{{ $pageLink($pagination['page'] + 1) }}">Siguiente</a>
                                    @endif
                                </span>
                            </div>
                        @endif
                        @if ($primaryKey)
                            @include('partials.record-form', [
                                'editing' => false,
                                'row' => [],
                                'formId' => 'new-record',
                                'primaryKey' => null,
                            ])
                        @endif
                    @else
                        <div class="panel" style="margin-top: 1.5rem">
                            <p class="textoSuave">Selecciona una base de datos y después una tabla.</p>
                        </div>
                    @endif
                </section>
            </div>
        </main>
    </div>
@endsection
