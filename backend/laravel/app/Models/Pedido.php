<?php

namespace App\Models;

use App\Models\Etapa;
use App\Models\LeadAtribucion;
use App\Models\MetaCampania;
use App\Models\ResponsableEtapa;
use App\Observers\PedidoObserver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[ObservedBy(PedidoObserver::class)]
class Pedido extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'pedidos';

    public const ESTADO_EN_PROGRESO = 'en_progreso';

    // Tipo de pedido: una reposición se vuelve a hacer porque la venta llegó mal (no se cobra)
    public const TIPO_VENTA = 'venta';
    // Prioridades válidas (antes había también baja y crítica; la migración las pasó a normal y alta)
    public const PRIORIDADES = ['normal', 'alta'];

    // Estados desde los que se puede crear una reposición (solo pedidos ya enviados)
    public const ESTADOS_REPONIBLES = ['enviado'];

    public const TIPO_REPOSICION = 'reposicion';

    // Motivo => etiqueta. Las claves son las mismas que el CHECK pedidos_motivo_reposicion_chk
    public const MOTIVOS_REPOSICION = [
        'falla_produccion' => 'Falla de producción',
        'error_diseno' => 'Error de diseño',
        'danado_envio' => 'Dañado en el envío',
        'faltante' => 'Faltante',
        'otro' => 'Otro',
    ];

    protected $with = ['ultimoEstado'];

    protected $attributes = [
        'tipo_pago' => 'parcial',
        'tipo' => self::TIPO_VENTA,
    ];

    public const ORIGEN_MANUAL = 'manual';
    public const ORIGEN_TIENDANUBE = 'tiendanube';
    public const ORIGEN_MERCADOLIBRE = 'mercadolibre';

    public const ORIGENES = [
        self::ORIGEN_MANUAL,
        self::ORIGEN_TIENDANUBE,
        self::ORIGEN_MERCADOLIBRE,
    ];

    public const CANALES_MARKETING = [
        'ctwa',
        'organico',
        'tiendanube',
        'mercadolibre',
        'local',
        'recomendacion',
        'otro',
    ];

    protected $fillable = [
        'cliente_id',
        'user_id',
        'codigo',
        'estado',
        'prioridad',
        'fecha_entrega',
        'precio',
        'comentario',
        'descripcion',
        'tipo_pago',
        'origen',
        'tiendanube_order_id',
        'mercadolibre_order_id',
        'mercadolibre_pack_id',
        'tipo',
        'pedido_origen_id',
        'motivo_reposicion',
        'lead_atribucion_id',
        'atribucion_tipo',
        'canal_marketing',
        'meta_campania_id',
        'capi_enviado_at',
    ];

    protected $casts = [
        'capi_enviado_at' => 'datetime',
    ];

    protected $appends = [
        'estado',
        'fecha_envio',
        'monto_pagado',
        'saldo_pendiente',
        'porcentaje_pagado',
        'estado_pago',
        'descripcion',
    ];

    public ?string $pendingInitialState = null;

    protected static function booted(): void
    {
        static::saving(function (Pedido $pedido) {
            if ($pedido->origen === self::ORIGEN_MERCADOLIBRE || $pedido->canal_marketing === self::ORIGEN_MERCADOLIBRE) {
                $pedido->prioridad = 'alta';
            }
        });

        static::created(function (Pedido $pedido) {
            if ($pedido->historialEstados()->count() === 0) {
                $initialState = $pedido->pendingInitialState ?? 'pendiente';
                $nuevoHistorial = $pedido->historialEstados()->create([
                    'estado' => $initialState,
                    'created_at' => now(),
                ]);
                $pedido->setRelation('ultimoEstado', $nuevoHistorial);
            }
        });
    }

    /**
     * Relación: El pedido pertenece a un cliente.
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    /**
     * Relación: El pedido fue creado por un usuario.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function leadAtribucion(): BelongsTo
    {
        return $this->belongsTo(LeadAtribucion::class, 'lead_atribucion_id');
    }

    public function metaCampania(): BelongsTo
    {
        return $this->belongsTo(MetaCampania::class, 'meta_campania_id');
    }

    /**
     * Relación Muchos a Muchos con Productos.
     * Incluye productos con soft delete (withTrashed) para que los pedidos existentes
     * sigan mostrando los productos que fueron dados de baja del catálogo.
     */
    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Producto::class, 'pedido_productos', 'pedido_id', 'producto_id')
            ->withTrashed()
            ->using(PedidoProducto::class)
            // Un producto puede repetirse en varias líneas con distintos atributos: cada una trae su pivot
            ->withPivot(['id', 'cantidad', 'atributos'])
            ->orderBy('pedido_productos.id') // las líneas en el orden en que se cargaron
            ->withTimestamps()
            // Al quitar un producto del pedido la fila se borra lógicamente: no debe seguir apareciendo
            ->wherePivotNull('deleted_at');
    }

    /**
     * Relación Uno a Muchos con Pagos.
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'pedido_id');
    }

    public function pago(): HasOne
    {
        return $this->hasOne(Pago::class, 'pedido_id')->latestOfMany();
    }

    public function comentarios(): HasMany
    {
        return $this->hasMany(ComentarioPedido::class, 'pedido_id')->latest();
    }

    public function tareas(): HasMany
    {
        return $this->hasMany(ResponsableEtapa::class, 'pedido_id');
    }

    /**
     * Líneas del pedido (pedido_productos) como modelos propios, con su id.
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(PedidoProducto::class, 'pedido_id')->orderBy('id');
    }

    /**
     * Reposición: la venta original que se repone.
     */
    public function pedidoOrigen(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_origen_id');
    }

    /**
     * Guía de envío en PDF cargada en el pedido (una por pedido). Para saber si existe usar withExists('guia').
     */
    public function guia(): HasOne
    {
        return $this->hasOne(Guia::class, 'pedido_id');
    }

    /**
     * Remito en PDF ya generado (uno por pedido). Para saber si existe usar withExists('remito').
     */
    public function remito(): HasOne
    {
        return $this->hasOne(Remito::class, 'pedido_id');
    }

    /**
     * Venta: las reposiciones que se hicieron de este pedido.
     */
    public function reposiciones(): HasMany
    {
        return $this->hasMany(Pedido::class, 'pedido_origen_id');
    }

    public function esReposicion(): bool
    {
        return $this->tipo === self::TIPO_REPOSICION;
    }

    public function etiquetaMotivoReposicion(): ?string
    {
        return self::MOTIVOS_REPOSICION[$this->motivo_reposicion] ?? null;
    }

    /**
     * Scope: solo ventas. Usarlo en todo lo que cuente o sume ventas (métricas, unidades vendidas).
     */
    public function scopeVentas(Builder $query): Builder
    {
        return $query->where('pedidos.tipo', self::TIPO_VENTA);
    }

    /**
     * Scope: solo reposiciones.
     */
    public function scopeDeReposicion(Builder $query): Builder
    {
        return $query->where('pedidos.tipo', self::TIPO_REPOSICION);
    }

    /**
     * Scope: pedidos cuyo último estado no es 'cancelado'.
     */
    public function scopeNoCancelados(Builder $query): Builder
    {
        return $query->whereDoesntHave('ultimoEstado', fn(Builder $q) => $q->where('estado', 'cancelado'));
    }

    /**
     * Scope: pedidos cuyo último estado es 'en_progreso'.
     */
    public function scopeEnProgreso(Builder $query): Builder
    {
        return $query->whereHas('ultimoEstado', fn(Builder $q) => $q->where('estado', self::ESTADO_EN_PROGRESO));
    }

    /**
     * Relación: Historial de estados del pedido.
     */
    public function historialEstados(): HasMany
    {
        return $this->hasMany(PedidoHistorialEstado::class, 'pedido_id');
    }

    /**
     * Relación: Último estado registrado del pedido.
     */
    public function ultimoEstado(): HasOne
    {
        return $this->hasOne(PedidoHistorialEstado::class, 'pedido_id')->latestOfMany(['created_at', 'id']);
    }



    // Accessor y Mutator para el estado basado 100% en la tabla de historial (pedido_historial_estado)
    public function getEstadoAttribute(): string
    {
        return $this->ultimoEstado?->estado ?? 'pendiente';
    }

    /**
     * Fecha en la que el pedido pasó a estado enviado / enviado_faltante (null si no está enviado).
     */
    public function getFechaEnvioAttribute(): ?string
    {
        $ultimo = $this->ultimoEstado;
        if (!$ultimo || !in_array($ultimo->estado, ['enviado', 'enviado_faltante'], true) || empty($ultimo->created_at)) {
            return null;
        }

        return Carbon::parse($ultimo->created_at)->toISOString();
    }

    public function setEstadoAttribute(?string $value): void
    {
        if ($value === null) {
            return;
        }
        if (!$this->exists) {
            $this->pendingInitialState = $value;
            return;
        }
        $current = $this->ultimoEstado?->estado;
        if ($current !== $value) {
            $nuevoHistorial = $this->historialEstados()->create([
                'estado' => $value,
                'created_at' => now(),
            ]);
            $this->setRelation('ultimoEstado', $nuevoHistorial);
        }
    }

    // Accessors para atributos dinámicos de pago
    protected ?float $cachedMontoPagado = null;

    public function getMontoPagadoAttribute(): float
    {
        if ($this->relationLoaded('pagos')) {
            return (float) $this->pagos->where('estado', 'pagado')->sum('monto');
        }
        if ($this->cachedMontoPagado !== null) {
            return $this->cachedMontoPagado;
        }
        return $this->cachedMontoPagado = (float) $this->pagos()->where('estado', 'pagado')->sum('monto');
    }

    public function getSaldoPendienteAttribute(): float
    {
        $precio = (float) ($this->precio ?? 0);
        return (float) max(0, $precio - $this->monto_pagado);
    }

    public function getPorcentajePagadoAttribute(): float
    {
        $precio = (float) ($this->precio ?? 0);
        if ($precio <= 0) {
            return 0.0;
        }
        return round(($this->monto_pagado / $precio) * 100, 2);
    }

    public function getEstadoPagoAttribute(): string
    {
        if ($this->monto_pagado <= 0) {
            return 'sin_pago';
        }
        $precio = (float) ($this->precio ?? 0);
        if ($this->monto_pagado >= $precio) {
            return 'pagado';
        }
        return 'parcial';
    }

    /**
     * Accesor para descripcion (alias de comentario).
     */
    public function getDescripcionAttribute(): ?string
    {
        return $this->comentario;
    }

    /**
     * Mutador para descripcion (alias de comentario).
     */
    public function setDescripcionAttribute(?string $value): void
    {
        $this->attributes['comentario'] = $value;
    }

    /**
     * Generar las tareas (responsables_etapas) del pedido a partir de las etapas de sus productos.
     *
     * Las tareas son la "foto" de las etapas que tenía cada producto al entrar al pedido:
     * - Un producto que todavía no tiene tareas en el pedido (pedido nuevo o producto recién agregado)
     *   recibe una tarea por cada etapa que tenga configurada en este momento.
     * - Un producto que ya tiene tareas no se toca acá. Los cambios de etapas del producto llegan
     *   solo a los pedidos activos, vía sincronizarTareasDeProducto() (ver PedidoWorkflowService).
     * - Se borran solo las tareas de los productos que se quitaron del pedido.
     */
    public function generarTareas(): void
    {
        $productIds = $this->productos()->pluck('productos.id')->all();

        // Tareas actuales con su etapa (incluye etapas ya quitadas del producto)
        $tareas = ResponsableEtapa::where('pedido_id', $this->id)->with('etapaProducto.etapa')->get();

        // Borrar las tareas de productos que ya no están en el pedido
        $tareasDeProductosQuitados = $tareas->filter(
            fn($tarea) => !$tarea->etapaProducto || !in_array($tarea->etapaProducto->producto_id, $productIds)
        );
        if ($tareasDeProductosQuitados->isNotEmpty()) {
            ResponsableEtapa::whereIn('id', $tareasDeProductosQuitados->pluck('id'))->delete();
        }
        $tareas = $tareas->diff($tareasDeProductosQuitados);

        // Productos que ya tienen tareas: se respeta su foto, solo se asegura el responsable de diseño
        $productosConTareas = $tareas->map(fn($tarea) => $tarea->etapaProducto->producto_id)->unique()->all();
        foreach ($tareas as $tarea) {
            if ($this->esEtapaDiseno($tarea->etapaProducto) && !empty($this->user_id) && $tarea->user_id !== $this->user_id) {
                $tarea->update(['user_id' => $this->user_id]);
            }
        }

        // Productos sin tareas: crear una tarea por cada etapa configurada hoy
        $productosSinTareas = array_diff($productIds, $productosConTareas);
        if (!empty($productosSinTareas)) {
            $this->crearTareas(EtapaProducto::whereIn('producto_id', $productosSinTareas)->with('etapa')->get());
        }
    }

    /**
     * Alinear las tareas de un producto del pedido con las etapas que el producto tiene configuradas hoy.
     * Solo se usa en pedidos activos (ver PedidoWorkflowService::ESTADOS_CON_ETAPAS_ACTUALIZABLES).
     * - Etapas nuevas del producto: se les crea la tarea.
     * - Etapas quitadas del producto: se borra su tarea si todavía no se empezó (pendiente o bloqueada).
     *   Si ya está en progreso o completada se conserva, para no perder el trabajo hecho.
     *
     * @return bool si se creó o borró alguna tarea
     */
    public function sincronizarTareasDeProducto(int $productoId): bool
    {
        $etapasActuales = EtapaProducto::where('producto_id', $productoId)->with('etapa')->get();
        // Incluye las etapas borradas (soft delete) para reconocer las tareas de etapas quitadas
        $todasLasEtapas = EtapaProducto::withTrashed()->where('producto_id', $productoId)->pluck('id');

        $tareas = ResponsableEtapa::where('pedido_id', $this->id)
            ->whereIn('etapa_producto_id', $todasLasEtapas)
            ->get();

        $tareasDeEtapasQuitadas = $tareas->filter(
            fn($tarea) => !$etapasActuales->contains('id', $tarea->etapa_producto_id)
                && in_array($tarea->estado, ['pendiente', 'bloqueada'], true)
        );
        if ($tareasDeEtapasQuitadas->isNotEmpty()) {
            ResponsableEtapa::whereIn('id', $tareasDeEtapasQuitadas->pluck('id'))->delete();
        }

        $etapasNuevas = $etapasActuales->reject(fn($ep) => $tareas->contains('etapa_producto_id', $ep->id));
        $this->crearTareas($etapasNuevas);

        return $tareasDeEtapasQuitadas->isNotEmpty() || $etapasNuevas->isNotEmpty();
    }

    /**
     * Crear una tarea por cada etapa de producto. Las que tienen dependencias arrancan bloqueadas;
     * la de diseño se asigna al vendedor del pedido y el resto al admin.
     *
     * @param Collection<int, EtapaProducto> $etapasProductos con la relación etapa cargada
     */
    private function crearTareas(Collection $etapasProductos): void
    {
        if ($etapasProductos->isEmpty()) {
            return;
        }

        $adminUser = User::whereHas('role', function ($q) {
            $q->where('slug', 'admin');
        })->first() ?? User::first();
        $adminUserId = $adminUser?->id;

        $conDependencias = DB::table('etapa_producto_dependencias')
            ->whereIn('etapa_producto_id', $etapasProductos->pluck('id'))
            ->pluck('etapa_producto_id')
            ->unique()
            ->all();

        foreach ($etapasProductos as $etapaProducto) {
            ResponsableEtapa::create([
                'pedido_id' => $this->id,
                'etapa_producto_id' => $etapaProducto->id,
                'user_id' => $this->esEtapaDiseno($etapaProducto) ? ($this->user_id ?? $adminUserId) : $adminUserId,
                'estado' => in_array($etapaProducto->id, $conDependencias) ? 'bloqueada' : 'pendiente',
            ]);
        }
    }

    /**
     * La etapa de diseño se asigna al vendedor del pedido (etapa_id 5 o por nombre).
     */
    private function esEtapaDiseno(?EtapaProducto $etapaProducto): bool
    {
        if (!$etapaProducto) {
            return false;
        }

        $nombre = mb_strtolower($etapaProducto->etapa->nombre ?? '');

        return (int) $etapaProducto->etapa_id === 5 || str_contains($nombre, 'diseño') || str_contains($nombre, 'diseno');
    }

    /**
     * Relación Uno a Muchos con Imágenes del Pedido.
     */
    public function imagenes(): HasMany
    {
        return $this->hasMany(PedidoImagen::class, 'pedido_id')->orderBy('es_principal', 'desc')->orderBy('orden', 'asc');
    }

    /**
     * Relación Uno a Uno con la Imagen Principal / Portada del Pedido.
     */
    public function imagenPrincipal(): HasOne
    {
        return $this->hasOne(PedidoImagen::class, 'pedido_id')->where('es_principal', true);
    }
}


