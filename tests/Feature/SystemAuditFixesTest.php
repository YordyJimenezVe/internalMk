<?php

namespace Tests\Feature;

use App\Models\Billing;
use App\Models\Container;
use App\Models\ExchangeRate;
use App\Models\Inventario;
use App\Models\Maintenance;
use App\Models\MaintenanceItem;
use App\Models\User;
use App\Services\BcvRateService;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SystemAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected User $superUser;
    protected User $basicUser;

    protected function setUp(): void
    {
        parent::setUp();

        $allPerms = [
            'view partida', 'manage partida',
            'view billing', 'manage billing',
            'view maintenance', 'create maintenance',
            'view reports', 'view bitacora',
            'manage users', 'manage roles',
        ];
        foreach ($allPerms as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $superRole = Role::firstOrCreate(['name' => 'Superusuario', 'guard_name' => 'web']);
        $superRole->syncPermissions($allPerms);

        $adminRole = Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
        $adminRole->syncPermissions(['manage users', 'view partida', 'manage partida', 'view billing', 'manage billing']);

        $vendedorRole = Role::firstOrCreate(['name' => 'Vendedor', 'guard_name' => 'web']);
        $vendedorRole->syncPermissions(['view partida']);

        $this->superUser = User::factory()->create(['rol' => 'Superusuario']);
        $this->superUser->syncRoles([$superRole]);

        $this->basicUser = User::factory()->create(['rol' => 'Vendedor']);
        $this->basicUser->syncRoles([$vendedorRole]);
    }

    public function test_debug_me_route_is_removed(): void
    {
        $this->actingAs($this->superUser)
            ->get('/debug-me')
            ->assertStatus(404);
    }

    public function test_protected_routes_block_unauthorized_users(): void
    {
        $this->actingAs($this->basicUser)
            ->post(route('temp_settings.update'), ['tasa_bcv' => 500])
            ->assertRedirect();

        $this->actingAs($this->basicUser)
            ->get(route('admin.notifications.index'))
            ->assertRedirect();

        $this->actingAs($this->basicUser)
            ->get(route('inventario.precio_pendiente'))
            ->assertRedirect();
    }

    public function test_container_sort_direction_blocks_sql_injection(): void
    {
        Container::create([
            'cod' => 'CONT-01',
            'expediente' => 'EXP-1',
            'motores' => 5,
            'cajas' => 2,
            'camaras' => 1,
            'accesorios' => 0,
        ]);

        $response = $this->actingAs($this->superUser)->get(route('container', [
            'sort' => 'total',
            'direction' => 'desc; DROP TABLE containers; --',
        ]));

        $response->assertStatus(200);
        $this->assertDatabaseHas('containers', ['cod' => 'CONT-01']);
    }

    public function test_container_show_calculates_profit_strictly_in_usd(): void
    {
        $container = Container::create([
            'cod' => 'CONT-USD',
            'expediente' => 'EXP-USD',
            'tasa_bcv' => 935.4319,
            'motores' => 1,
        ]);

        Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12',
            'año' => '2020',
            'status' => 'VENDIDO',
            'container_id' => $container->id,
            'costo' => 800.00,
            'costo_importacion_unitario' => 752716.80,
            'prorrateo_gastos' => 0.00,
            'tasa_bcv' => 935.4319,
            'price' => '752716.80',
            'price_sale' => '1200.00',
        ]);

        $response = $this->actingAs($this->superUser)->get(route('showContainer', $container->id));
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->where('stats.financials.total_revenue', 1200)
            ->where('stats.financials.total_profit', 400)
        );
    }

    public function test_pricing_service_matches_exact_invoice_and_respects_camera_prorrateo_and_conciliado(): void
    {
        $container = Container::create([
            'cod' => 'CONT-28',
            'expediente' => 'EXP-777',
            'tasa_bcv' => 935.4319,
            'prorrateo_gastos' => 1437.06,
            'porcentaje_utilidad' => 20.00,
        ]);

        // Motor con 20% exacto -> 627264.00 * 1.20 = 752716.80
        $motor = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12/430 HP',
            'año' => '2020',
            'status' => 'DISPONIBLE',
            'container_id' => $container->id,
            'costo_importacion_unitario' => 627264.00,
            'prorrateo_gastos' => 0.00,
            'porcentaje_utilidad' => 20.00,
            'tasa_bcv' => 935.4319,
            'price' => '0.00',
        ]);

        // Añadir mantenimiento con 1 factura PENDIENTE (no debe sumarse) y 1 CONCILIADA (sí debe sumarse)
        $maint = Maintenance::create([
            'fecha' => now()->format('Y-m-d'),
            'descripcion' => 'Revisión',
            'tipo' => 'PREVENTIVO',
            'status' => 'EN PROCESO',
            'partida_id' => $motor->id,
            'cedula_mecanico' => 0,
            'nombre_mecanico' => 'TEST',
            'apellido_mecanico' => 'MECANICO',
        ]);
        MaintenanceItem::create([
            'maintenance_id' => $maint->id,
            'type' => 'REPUESTO',
            'description' => 'Pieza sin conciliar',
            'cost' => 1000,
            'document_type' => 'FACTURA',
            'base_imponible' => 500,
            'status' => 'RETORNADO',
        ]);
        MaintenanceItem::create([
            'maintenance_id' => $maint->id,
            'type' => 'REPUESTO',
            'description' => 'Pieza conciliada',
            'cost' => 2000,
            'document_type' => 'FACTURA',
            'base_imponible' => 1000,
            'status' => 'CONCILIADO',
        ]);

        $pricing = app(PricingService::class);
        $this->assertEquals(1000.00, $pricing->resolveWorkshopCostBs($motor->fresh(['maintenances.items'])));

        // Cámara no debe heredar el prorrateo general del contenedor
        $camara = Inventario::create([
            'tipo' => 'CÁMARA',
            'origen' => 'IMPORTADO',
            'marca' => 'FORD',
            'modelo' => '5.4L',
            'año' => '2010',
            'status' => 'DISPONIBLE',
            'container_id' => $container->id,
            'costo_importacion_unitario' => 50000.00,
            'prorrateo_gastos' => 0.00,
            'porcentaje_utilidad' => 10.00,
            'tasa_bcv' => 935.4319,
            'price' => '0.00',
        ]);
        $camaraFresh = $camara->fresh('container');
        $camaraFresh->prorrateo_gastos = null;
        $this->assertEquals(0.0, $pricing->resolveProrrateoBs($camaraFresh));
    }

    public function test_updating_inventory_tasa_does_not_mutate_container_and_container_update_protects_sold_items(): void
    {
        $container = Container::create([
            'cod' => 'CONT-SAFE',
            'expediente' => 'EXP-SAFE',
            'tasa_bcv' => 736.0000,
            'prorrateo_gastos' => 1000.00,
            'porcentaje_utilidad' => 20.00,
        ]);

        $soldItem = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'marca' => 'CUMMINS',
            'modelo' => '6CT',
            'año' => '2018',
            'condicion' => 'APLICA',
            'status' => 'VENDIDO',
            'expediente' => 'EXP-SAFE',
            'container_id' => $container->id,
            'costo_importacion_unitario' => 100000.00,
            'tasa_bcv' => 736.0000,
            'price' => '120000.00',
            'price_sale' => '500.00',
        ]);

        $availItem = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12',
            'año' => '2020',
            'condicion' => 'APLICA',
            'status' => 'DISPONIBLE',
            'expediente' => 'EXP-SAFE',
            'container_id' => $container->id,
            'costo_importacion_unitario' => 752716.80,
            'tasa_bcv' => 736.0000,
            'price' => '752716.80',
            'price_sale' => '933.42',
        ]);

        // Editar tasa en el motor disponible no debe alterar la tasa del contenedor
        $this->actingAs($this->superUser)->post(route('updateInventario', $availItem->id), [
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'container_id' => $container->id,
            'expediente' => 'EXP-SAFE',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12',
            'año' => '2020',
            'condicion' => 'APLICA',
            'status' => 'DISPONIBLE',
            'costo_importacion_unitario' => '752716.80',
            'tasa_bcv' => '935.4319',
            'price' => '752716.80',
            'price_sale' => '933.42',
        ])->assertSessionHasNoErrors();

        $this->assertEquals(736.0000, (float) $container->fresh()->tasa_bcv);

        // Editar el contenedor no debe sobreescribir el precio de venta histórico del ítem VENDIDO
        $this->actingAs($this->superUser)->post(route('updateContainer', $container->id), [
            'cod' => 'CONT-SAFE',
            'expediente' => 'EXP-SAFE',
            'tasa_bcv' => 950.0000,
            'prorrateo_gastos' => 2000.00,
            'porcentaje_utilidad' => 25.00,
        ])->assertSessionHasNoErrors();

        $this->assertEquals('500.00', $soldItem->fresh()->price_sale);
        $this->assertEquals('120000.00', $soldItem->fresh()->price);
    }

    public function test_annulled_billing_does_not_block_returned_item_and_releases_second_partida(): void
    {
        $cam1 = Inventario::create([
            'tipo' => 'CÁMARA',
            'origen' => 'NACIONAL',
            'marca' => 'FORD',
            'modelo' => '5.4L',
            'año' => '2012',
            'status' => 'VENDIDO',
            'price' => '100.00',
        ]);
        $cam2 = Inventario::create([
            'tipo' => 'CÁMARA',
            'origen' => 'NACIONAL',
            'marca' => 'FORD',
            'modelo' => '5.4L',
            'año' => '2012',
            'status' => 'VENDIDO',
            'price' => '100.00',
        ]);

        $bill = Billing::create([
            'fecha' => now()->format('Y-m-d'),
            'hora' => '10:00:00',
            'partida_id' => $cam1->id,
            'second_partida_id' => $cam2->id,
            'numero_factura' => 'FAC-9999',
            'status' => 'ACTIVA',
            'total' => 200.00,
        ]);

        // Devolución TOTAL debe liberar ambas cámaras y anular la factura
        $this->actingAs($this->superUser)->post(route('billing.returnSubmit', $bill->id), [
            'return_type' => 'TOTAL',
            'numero_nota_credito' => 'NC-001',
        ])->assertSessionHasNoErrors();

        $this->assertEquals('ANULADA', $bill->fresh()->status);
        $this->assertEquals('DISPONIBLE', $cam1->fresh()->status);
        $this->assertEquals('DISPONIBLE', $cam2->fresh()->status);

        // Ambas cámaras deben reaparecer en el filtro DISPONIBLE
        $response = $this->actingAs($this->superUser)->get(route('inventario', ['status' => 'DISPONIBLE']));
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->has('partidas.data', 2));
    }

    public function test_billing_destroy_restores_inventory_status_safely(): void
    {
        $motor = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'TOYOTA',
            'modelo' => '1ZZ',
            'año' => '2010',
            'status' => 'VENDIDO',
            'price' => '500.00',
        ]);

        $bill = Billing::create([
            'fecha' => now()->format('Y-m-d'),
            'hora' => '11:00:00',
            'partida_id' => $motor->id,
            'numero_factura' => 'FAC-DEL-1',
            'status' => 'ACTIVA',
            'total' => 500.00,
        ]);

        $this->actingAs($this->superUser)
            ->delete(route('deleteBilling', $bill->id))
            ->assertRedirect(route('billing'));

        $this->assertDatabaseMissing('billings', ['id' => $bill->id]);
        $this->assertEquals('DISPONIBLE', $motor->fresh()->status);
    }

    public function test_user_controller_syncs_rol_validates_password_and_blocks_superusuario_escalation(): void
    {
        $admin = User::factory()->create(['rol' => 'Administrador']);
        $admin->syncRoles(['Administrador']);

        // Un Administrador no puede crear un Superusuario
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Intento Escalacion',
            'email' => 'escalacion@example.com',
            'password' => 'password123',
            'role' => 'Superusuario',
        ])->assertSessionHasErrors('role');

        // Crear un Vendedor sincroniza users.rol
        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Vendedor Nuevo',
            'email' => 'vendedor.nuevo@example.com',
            'password' => 'password123',
            'role' => 'Vendedor',
        ])->assertSessionHasNoErrors();

        $created = User::where('email', 'vendedor.nuevo@example.com')->first();
        $this->assertNotNull($created);
        $this->assertEquals('Vendedor', $created->rol);

        // Actualizar con contraseña corta (< 8) debe fallar validación
        $this->actingAs($admin)->put(route('users.update', $created->id), [
            'name' => 'Vendedor Nuevo',
            'email' => 'vendedor.nuevo@example.com',
            'password' => '123',
            'role' => 'Vendedor',
        ])->assertSessionHasErrors('password');
    }

    public function test_vehicle_types_batch_endpoint_and_bcv_cache_work(): void
    {
        ExchangeRate::create(['rate' => 936.9604, 'source' => 'BCV']);
        $bcv = app(BcvRateService::class);
        $bcv->clearCache();
        $this->assertEquals(936.9604, $bcv->getLatestRate());

        $response = $this->actingAs($this->superUser)->postJson(route('inventario.vehicle_types_batch'), [
            'items' => [
                ['id' => 1, 'marca' => 'TOYOTA', 'modelo' => '1ZZ', 'ano' => '2005'],
                ['id' => 2, 'marca' => 'TOYOTA', 'modelo' => '2TR', 'ano' => '2012'],
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('1.tipo_vehiculo', 'Automóvil');
        $response->assertJsonPath('2.tipo_vehiculo', 'Camioneta');
    }
}
