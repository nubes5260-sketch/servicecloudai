<x-modal-form
  :titulo="($usuario->exists ? 'Editar' : 'Nuevo').' · Usuarios'"
  :accion="$usuario->exists ? route('usuarios.update', $usuario) : route('usuarios.store')"
  :metodo="$usuario->exists ? 'PUT' : 'POST'">
  <x-form-field nombre="nombre" etiqueta="Nombre completo" :valor="$usuario->nombre" requerido />
  <x-form-field nombre="email" etiqueta="Correo" tipo="email" :valor="$usuario->email" requerido autocomplete="off" />
  @if ($organizaciones)
    <x-form-field nombre="organizacion_id" etiqueta="Organización" :opciones="$organizaciones" vacio="— Ninguna (solo Administrador SaaS) —" ayuda="Déjala vacía únicamente para un Administrador SaaS." />
  @else
    <x-meta-box etiqueta="Organización" :valor="$usuario->organizacion?->razon_social ?? ($usuario->exists ? 'ServiceCloud AI' : auth()->user()->organizacion?->razon_social)" />
  @endif
  <x-form-field nombre="rol" etiqueta="Rol" :valor="$rolActual" :opciones="$roles" requerido />
  @php
      // Para un técnico el cargo es su especialidad: una categoría de tickets o «General»
      $tecnico = App\Enums\Rol::Tecnico->value;
      $esTecnico = old('rol', $rolActual) === $tecnico;
      $cargo = trim((string) old('cargo', $usuario->cargo));
      $nombresCategoria = collect($especialidades)->pluck('nombre')->unique();
      $especialidad = $cargo === '' || strcasecmp($cargo, App\Services\CargaTecnicos::GENERAL) === 0
          ? App\Services\CargaTecnicos::GENERAL
          : (App\Services\CargaTecnicos::especialidadDe($cargo, $nombresCategoria) ?? $cargo);
  @endphp
  <div class="form-group" data-campo="cargo" data-cargo="{{ $tecnico }}">
    <label for="{{ $esTecnico ? 'f_cargo_especialidad' : 'f_cargo' }}">Cargo</label>
    <select class="form-control @error('cargo') is-invalid @enderror" id="f_cargo_especialidad" name="cargo" data-cargo-tecnico @disabled(! $esTecnico) @if (! $esTecnico) hidden @endif>
      <option value="{{ App\Services\CargaTecnicos::GENERAL }}">General (todas las categorías)</option>
      @foreach ($especialidades as $categoria)
        <option value="{{ $categoria['nombre'] }}" @if ($categoria['org']) data-org="{{ $categoria['org'] }}" @endif @selected($especialidad === $categoria['nombre'])>{{ $categoria['nombre'] }}</option>
      @endforeach
      @if ($esTecnico && $especialidad !== App\Services\CargaTecnicos::GENERAL && ! $nombresCategoria->contains($especialidad))
        <option value="{{ $especialidad }}" selected>{{ $especialidad }} (sin especialidad)</option>
      @endif
    </select>
    <input class="form-control @error('cargo') is-invalid @enderror" id="f_cargo" name="cargo" type="text" value="{{ $cargo }}" data-cargo-otro @disabled($esTecnico) @if ($esTecnico) hidden @endif />
    <span class="form-hint" data-cargo-tecnico @if (! $esTecnico) hidden @endif>Especialidad: los tickets de esa categoría se asignan primero a este técnico.</span>
    @error('cargo')<span class="form-error">{{ $message }}</span>@else<span class="form-error" hidden></span>@enderror
  </div>
  <x-form-field nombre="telefono" etiqueta="Teléfono" :valor="$usuario->telefono" />
  <x-form-field nombre="estado" etiqueta="Estado" :valor="$usuario->estado" :opciones="App\Enums\EstadoUsuario::opciones()" requerido />
  <div></div>
  <x-form-field nombre="password" :etiqueta="$usuario->exists ? 'Nueva contraseña (opcional)' : 'Contraseña'" tipo="password" :requerido="! $usuario->exists" autocomplete="new-password" ayuda="Mínimo 8 caracteres." />
  <x-form-field nombre="password_confirmation" etiqueta="Confirmar contraseña" tipo="password" autocomplete="new-password" />
</x-modal-form>
