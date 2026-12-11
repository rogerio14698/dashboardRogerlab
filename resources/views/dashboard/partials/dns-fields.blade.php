@php($value = fn (string $field, $default = '') => old($field, $record[$field] ?? $default))
@if ($record)
    {{-- El tipo de un registro existente no se puede cambiar: el servidor lo comprueba contra Cloudflare. --}}
    <input type="hidden" name="type" value="{{ $record['type'] }}">
    <p class="campo">Tipo: <strong>{{ $record['type'] }}</strong> <small class="textoSuave">(no editable)</small></p>
@else
    <label class="campo">Tipo
        <select name="type" required>
            @foreach ($types as $type)
                <option value="{{ $type }}" @selected(old('type', 'A') === $type)>{{ $type }}</option>
            @endforeach
        </select>
    </label>
@endif
<label class="campo">Nombre
    <input name="name" value="{{ $value('name') }}" maxlength="253" required placeholder="www.ejemplo.es o @">
</label>
<label class="campo">Contenido
    <input name="content" value="{{ $value('content') }}" maxlength="2048" required>
</label>
<label class="campo">TTL (1 = automático, 60-86400)
    <input name="ttl" type="number" min="1" max="86400" value="{{ $value('ttl', 1) }}" required>
</label>
<label class="campo">Prioridad (solo MX)
    <input name="priority" type="number" min="0" max="65535" value="{{ $value('priority') }}">
</label>
<label class="campo">
    <input type="checkbox" name="proxied" value="1" @checked((bool) $value('proxied', false))> Pasar por el proxy de Cloudflare (solo A, AAAA y CNAME)
</label>
