<?php

namespace App\Http\Controllers;

use App\Domain\Database\CellPresenter;
use App\Domain\Database\ColumnType;
use App\Domain\Database\ColumnValue;
use App\Domain\Database\DatabaseAccess;
use App\Domain\Database\InvalidColumnValue;
use App\Domain\Database\LikePattern;
use App\Domain\Database\PrimaryKey;
use App\Domain\Database\RowGuardViolation;
use App\Domain\Database\RowMutator;
use App\Domain\Database\RowNotFound;
use App\Http\Requests\DatabaseBrowseRequest;
use App\Http\Requests\DatabaseRowRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\View\View;

class DatabaseController extends Controller
{
    public function __construct(private readonly DatabaseAccess $access, private readonly RowMutator $mutator)
    {
    }

    /**
     * Muestra el explorador. La base, tabla, página y búsqueda llegan como query parameters.
     * Esto permite compartir una URL concreta como /data-base?database=app&table=users.
     */
    public function index(DatabaseBrowseRequest $request): View
    {
        $databases = $this->databases();
        $database = $request->string('database')->toString();
        $table = $request->string('table')->toString();
        $tables = [];
        $columns = [];
        $rows = [];
        $cells = [];
        $pagination = null;
        $primaryKey = null;
        $canIdentify = false;
        $loadError = null;

        if ($database !== '') {
            $this->ensureDatabaseExists($database, $databases);
            $tables = $this->tables($database);
        }

        if ($table !== '') {
            $this->ensureTableExists($table, $tables);
            $columns = $this->columns($database, $table);
            $primaryKey = PrimaryKey::single($columns);
            $keyColumn = $primaryKey === null ? null : collect($columns)->firstWhere('name', $primaryKey);
            // Sin el valor real de la clave (p. ej. clave binaria) no se puede identificar la fila.
            $canIdentify = $keyColumn !== null && ! ColumnType::isBinary($keyColumn) && ! ColumnType::isBit($keyColumn);

            try {
                [$rows, $pagination] = $this->rows($database, $table, $columns, $request);
            } catch (QueryException $exception) {
                report($exception);
                $loadError = 'No se han podido cargar los registros. El error se ha registrado en el servidor.';
            }

            foreach ($rows as $index => $row) {
                foreach ($columns as $column) {
                    $cells[$index][$column['name']] = CellPresenter::present($column, $row[$column['name']] ?? null);
                }
            }
        }

        return view('dashboard.database', compact(
            'databases', 'database', 'tables', 'table', 'columns', 'rows', 'cells', 'pagination', 'primaryKey', 'canIdentify', 'loadError'
        ));
    }

    /** Inserta una fila usando únicamente las columnas reales y editables de la tabla. */
    public function store(DatabaseRowRequest $request): RedirectResponse
    {
        [$database, $table, $columns] = $this->selectedTable($request);
        $this->requirePrimaryKey($columns, 'insertar');
        $values = $this->writableValues($request, $columns, false);

        abort_if($values === [], 422, 'No hay valores para insertar.');

        try {
            DB::insert(
                sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->qualifiedTable($database, $table), implode(', ', array_map($this->identifier(...), array_keys($values))), implode(', ', array_fill(0, count($values), '?'))),
                array_values($values),
            );
        } catch (QueryException $exception) {
            report($exception);
            abort(500, 'No se ha podido completar la operación. El error se ha registrado en el servidor.');
        }

        return $this->backToTable($database, $table)->with('success', 'Registro creado correctamente.');
    }

    /** Actualiza una fila. Solo se admite una clave primaria de una sola columna (ver PrimaryKey). */
    public function update(DatabaseRowRequest $request): RedirectResponse
    {
        [$database, $table, $columns] = $this->selectedTable($request);
        $primaryKey = $this->requirePrimaryKey($columns, 'editar');

        $primaryValue = $this->primaryValue($request, $columns, $primaryKey);
        $values = $this->writableValues($request, $columns, true);
        abort_if($values === [], 422, 'No hay cambios para guardar.');

        $assignments = [];
        foreach ($values as $column => $value) {
            $assignments[$this->identifier($column)] = $value;
        }

        $result = $this->mutate(fn () => $this->mutator->update(
            $this->qualifiedTable($database, $table), $this->identifier($primaryKey), $primaryValue, $assignments,
        ));

        return $this->backToTable($database, $table)->with('success', $result === RowMutator::UNCHANGED
            ? 'El registro ya tenía esos valores; no se ha modificado nada.'
            : 'Registro actualizado correctamente.');
    }

    /** Elimina una fila identificada por su clave primaria de una sola columna. */
    public function destroy(DatabaseRowRequest $request): RedirectResponse
    {
        [$database, $table, $columns] = $this->selectedTable($request);
        $primaryKey = $this->requirePrimaryKey($columns, 'eliminar');

        $primaryValue = $this->primaryValue($request, $columns, $primaryKey);

        $this->mutate(fn () => $this->mutator->delete(
            $this->qualifiedTable($database, $table), $this->identifier($primaryKey), $primaryValue,
        ));

        return $this->backToTable($database, $table)->with('success', 'Registro eliminado correctamente.');
    }

    /** Traduce los errores del mutador a respuestas HTTP sin exponer SQL. */
    private function mutate(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (RowNotFound) {
            abort(404, 'El registro no existe.');
        } catch (RowGuardViolation) {
            abort(409, 'La operación se ha cancelado porque habría afectado a más de una fila.');
        } catch (QueryException $exception) {
            report($exception);
            abort(500, 'No se ha podido completar la operación. El error se ha registrado en el servidor.');
        }
    }

    private function requirePrimaryKey(array $columns, string $action): string
    {
        $primaryKey = PrimaryKey::single($columns);
        abort_if($primaryKey === null, 422, "No se puede {$action} filas: la tabla necesita una clave primaria de una sola columna.");

        return $primaryKey;
    }

    /** Bases administrables: excluye los esquemas internos y la base del propio dashboard (ver DatabaseAccess). */
    private function databases(): array
    {
        return $this->access->allowed();
    }

    /** Devuelve los nombres de tabla de una base cuya existencia ya se ha validado. */
    protected function tables(string $database): array
    {
        return collect(DB::select('SHOW TABLES FROM ' . $this->identifier($database)))
            ->map(fn (object $row) => (string) array_values((array) $row)[0])
            ->values()
            ->all();
    }

    /** DESCRIBE aporta los tipos, nulabilidad, valores por defecto y clave primaria para la UI y el CRUD. */
    protected function columns(string $database, string $table): array
    {
        return collect(DB::select('DESCRIBE ' . $this->qualifiedTable($database, $table)))
            ->map(fn (object $column) => [
                'name' => $column->Field,
                'type' => $column->Type,
                'nullable' => $column->Null === 'YES',
                'key' => $column->Key,
                'default' => $column->Default,
                'extra' => $column->Extra,
            ])
            ->all();
    }

    /**
     * Consulta una página de filas en la base de datos (LIMIT/OFFSET), sin COUNT: se pide una fila de más para
     * saber si hay página siguiente. Solo se busca en columnas de texto, con LIKE escapado y valores enlazados.
     * Los valores enormes o binarios se recortan en la consulta para no cargarlos enteros.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function rows(string $database, string $table, array $columns, DatabaseBrowseRequest $request): array
    {
        $perPage = $request->perPage();
        $page = $request->page();
        $term = $request->term();
        $where = '';
        $bindings = [];
        $searchable = true;

        if ($term !== null) {
            $textColumns = array_values(array_filter($columns, ColumnType::isSearchable(...)));
            $searchable = $textColumns !== [];

            if (! $searchable) {
                return [[], ['page' => $page, 'perPage' => $perPage, 'hasMore' => false, 'term' => $term, 'searchable' => false]];
            }

            $pattern = LikePattern::contains($term);
            $where = ' WHERE '.implode(' OR ', array_map(function (array $column) use (&$bindings, $pattern): string {
                $bindings[] = $pattern;

                return $this->identifier($column['name']).' LIKE ? ESCAPE \''.LikePattern::ESCAPE.'\'';
            }, $textColumns));
        }

        $sql = 'SELECT '.$this->selectList($columns).' FROM '.$this->qualifiedTable($database, $table).$where
            .$this->orderBy($columns).' LIMIT ? OFFSET ?';
        $rows = array_map(fn (object $row): array => (array) $row,
            DB::select($sql, [...$bindings, $perPage + 1, ($page - 1) * $perPage]));

        return [array_slice($rows, 0, $perPage), [
            'page' => $page,
            'perPage' => $perPage,
            'hasMore' => count($rows) > $perPage,
            'term' => $term,
            'searchable' => $searchable,
        ]];
    }

    /** Lista de columnas a leer: longitud en lugar del contenido binario y vista previa de los textos largos. */
    private function selectList(array $columns): string
    {
        return implode(', ', array_map(function (array $column): string {
            $name = $this->identifier($column['name']);

            return match (true) {
                ColumnType::isBinary($column) => "CASE WHEN {$name} IS NULL THEN NULL ELSE LENGTH({$name}) END AS {$name}",
                ColumnType::isBit($column) => "{$name} + 0 AS {$name}",
                $column['key'] !== 'PRI' && ColumnType::needsPreview($column) => 'SUBSTR('.$name.', 1, '.(CellPresenter::PREVIEW_LENGTH + 1).") AS {$name}",
                default => $name,
            };
        }, $columns));
    }

    /**
     * Orden estable sin entrada del usuario: la clave primaria (simple o compuesta, que es única) o, si no hay,
     * las columnas baratas de ordenar en el orden de la tabla. Nunca se inventa una columna identificadora.
     */
    private function orderBy(array $columns): string
    {
        $keys = array_filter($columns, static fn (array $column): bool => $column['key'] === 'PRI');
        $order = $keys !== [] ? $keys : array_filter($columns, ColumnType::isOrderable(...));

        return $order === [] ? '' : ' ORDER BY '.implode(', ', array_map(fn (array $column): string => $this->identifier($column['name']), $order));
    }

    /** Verifica base, tabla y columnas antes de crear SQL con identificadores dinámicos. */
    private function selectedTable(Request $request): array
    {
        $databases = $this->databases();
        $database = $request->string('database')->toString();
        $this->ensureDatabaseExists($database, $databases);
        $tables = $this->tables($database);
        $table = $request->string('table')->toString();
        $this->ensureTableExists($table, $tables);

        return [$database, $table, $this->columns($database, $table)];
    }

    /**
     * Valida cada valor contra el tipo real de su columna y devuelve solo lo que debe escribirse.
     * Se excluyen auto_increment, columnas generadas y (al editar) la clave primaria. Un campo vacío es
     * NULL en tipos no textuales nullables, el valor por defecto si lo hay (INSERT) o un error; en texto
     * es una cadena vacía. Un NULL explícito se pide con `nulls[]` y solo se acepta en columnas nullables.
     */
    private function writableValues(Request $request, array $columns, bool $updating): array
    {
        $input = $request->input('values', []);
        abort_unless(is_array($input), 422, 'Los valores deben enviarse como un objeto.');
        $nulls = $request->input('nulls', []);
        abort_unless(is_array($nulls) && array_is_list($nulls), 422, 'Los NULL explícitos deben enviarse como una lista de nombres de columna.');

        $editable = [];
        foreach ($columns as $column) {
            if (! (str_contains(strtolower($column['extra']), 'auto_increment')
                || ColumnValue::isGenerated($column)
                || ($updating && $column['key'] === 'PRI'))) {
                $editable[$column['name']] = $column;
            }
        }
        $byName = array_column($columns, null, 'name');

        $values = [];
        $errors = [];

        if (count($nulls) !== count(array_unique($nulls))) {
            $errors[] = 'La lista de NULL explícitos contiene columnas repetidas.';
        }
        foreach (array_unique($nulls) as $name) {
            if (! isset($byName[$name])) {
                $errors[] = "NULL explícito: la columna «{$name}» no existe.";
            } elseif (! isset($editable[$name])) {
                $errors[] = "Columna «{$name}»: no se puede modificar desde el panel.";
            } elseif (! $byName[$name]['nullable']) {
                $errors[] = "Columna «{$name}»: no admite NULL.";
            } elseif (($input[$name] ?? '') !== '') {
                $errors[] = "Columna «{$name}»: no puede recibir a la vez un valor y NULL.";
            }
        }
        abort_if($errors !== [], 422, implode(' ', $errors));

        foreach ($editable as $name => $column) {
            $name = (string) $name;
            if (in_array($name, $nulls, true)) {
                $values[$name] = null;
                continue;
            }

            if (! array_key_exists($name, $input)) {
                continue;
            }

            try {
                [$write, $value] = ColumnValue::forWrite($column, (string) ($input[$name] ?? ''), ! $updating);
            } catch (InvalidColumnValue $exception) {
                $errors[] = $exception->getMessage();
                continue;
            }

            if ($write) {
                $values[$name] = $value;
            }
        }

        abort_if($errors !== [], 422, implode(' ', $errors));

        return $values;
    }

    /** Valida la clave primaria recibida con el tipo real de su columna (p. ej. `1abc` no equivale a `1`). */
    private function primaryValue(Request $request, array $columns, string $primaryKey): string|int
    {
        $raw = $request->input('primary_value');
        abort_if($raw === null || $raw === '', 422, 'Falta el valor de la clave primaria.');

        $column = collect($columns)->firstWhere('name', $primaryKey);

        try {
            return ColumnValue::normalize($column, (string) $raw);
        } catch (InvalidColumnValue $exception) {
            abort(422, 'Clave primaria no válida. '.$exception->getMessage());
        }
    }

    /** MariaDB permite usar acentos graves en identificadores; además se escapan antes de interpolarlos. */
    private function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function qualifiedTable(string $database, string $table): string
    {
        return $this->identifier($database) . '.' . $this->identifier($table);
    }

    private function ensureDatabaseExists(string $database, array $databases): void
    {
        // Doble comprobación: la regla de bloqueo se aplica aunque el listado cambie.
        abort_if($this->access->isBlocked($database), 404, 'Base de datos no encontrada.');
        abort_unless(in_array($database, $databases, true), 404, 'Base de datos no encontrada.');
    }

    private function ensureTableExists(string $table, array $tables): void
    {
        abort_unless(in_array($table, $tables, true), 404, 'Tabla no encontrada.');
    }

    private function backToTable(string $database, string $table): RedirectResponse
    {
        return redirect()->route('database.index', compact('database', 'table'));
    }
}