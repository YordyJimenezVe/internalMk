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

    public function test_billing_store_rejects_empty_and_duplicate_invoice_numbers_and_double_return(): void
    {
        $motor1 = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'CHEVROLET',
            'modelo' => '5.3L',
            'año' => '2015',
            'codInv' => '9001',
            'status' => 'DISPONIBLE',
            'price' => '500.00',
        ]);
        $motor2 = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'FORD',
            'modelo' => '5.4L',
            'año' => '2014',
            'codInv' => '9002',
            'status' => 'DISPONIBLE',
            'price' => '600.00',
        ]);

        // 1. Campos vacíos obligatorios deben rechazarse
        $this->actingAs($this->superUser)->post(route('storeBilling'), [
            'partida_id' => $motor1->id,
            'fecha' => now()->format('Y-m-d'),
            'hora' => '09:00',
            'numero_factura' => '',
            'client_name' => '',
            'precio_total' => '100,00',
            'idempotency_key' => 'test-empty-1',
        ])->assertSessionHasErrors(['numero_factura', 'client_name']);

        $this->assertEquals(0, Billing::count());

        // 2. Factura válida se crea correctamente
        $this->actingAs($this->superUser)->post(route('storeBilling'), [
            'partida_id' => $motor1->id,
            'fecha' => now()->format('Y-m-d'),
            'hora' => '09:05',
            'numero_factura' => 'FAC-UNICA-100',
            'numero_control' => 'CTRL-100',
            'client_name' => 'EMPRESA TEST C.A.',
            'client_cedula' => 'J-12345678-9',
            'big' => '1.000,00',
            'iva' => '160,00',
            'precio_total' => '1.160,00',
            'value_divisa' => '100.0000',
            'divisa' => '10.00',
            'bs' => '0,00',
            'observaciones' => 'MOTOR COMPLETO',
            'idempotency_key' => 'test-valid-1',
        ])->assertRedirect(route('billing'));

        $this->assertEquals(1, Billing::count());
        $this->assertEquals('VENDIDO', $motor1->fresh()->status);

        // 3. Número de factura duplicado activo debe rechazarse
        $this->actingAs($this->superUser)->post(route('storeBilling'), [
            'partida_id' => $motor2->id,
            'fecha' => now()->format('Y-m-d'),
            'hora' => '09:10',
            'numero_factura' => 'FAC-UNICA-100',
            'client_name' => 'OTRO CLIENTE',
            'precio_total' => '1.160,00',
            'idempotency_key' => 'test-dup-2',
        ])->assertSessionHas('error');

        $this->assertEquals(1, Billing::count());
        $this->assertEquals('DISPONIBLE', $motor2->fresh()->status);

        // 4. Doble anulación no debe generar doble ReverseBill
        $bill = Billing::first();
        $this->actingAs($this->superUser)->post(route('billing.returnSubmit', $bill->id), [
            'return_type' => 'TOTAL',
            'numero_nota_credito' => 'NC-100',
        ])->assertRedirect(route('billing'));

        $this->assertEquals('ANULADA', $bill->fresh()->status);
        $this->assertEquals(1, \App\Models\ReverseBill::count());

        $this->actingAs($this->superUser)->post(route('billing.returnSubmit', $bill->id), [
            'return_type' => 'TOTAL',
            'numero_nota_credito' => 'NC-100-DUP',
        ])->assertSessionHas('error');

        $this->assertEquals(1, \App\Models\ReverseBill::count());

        // 5. Permitir facturar solo con numero_control (sin numero_factura)
        $this->actingAs($this->superUser)->post(route('storeBilling'), [
            'partida_id' => $motor2->id,
            'fecha' => now()->format('Y-m-d'),
            'hora' => '09:15',
            'numero_factura' => '',
            'numero_control' => 'CTRL-SOLO-200',
            'client_name' => 'CLIENTE SOLO CONTROL',
            'client_cedula' => 'V-22334455',
            'big' => '1.000,00',
            'iva' => '160,00',
            'precio_total' => '1.160,00',
            'value_divisa' => '100.0000',
            'divisa' => '10.00',
            'bs' => '0,00',
            'observaciones' => 'MOTOR COMPLETO',
            'idempotency_key' => 'test-only-control-3',
        ])->assertRedirect(route('billing'));

        $this->assertEquals(2, Billing::count());
        $this->assertEquals('VENDIDO', $motor2->fresh()->status);
        $this->assertDatabaseHas('billings', [
            'partida_id' => $motor2->id,
            'numero_control' => 'CTRL-SOLO-200',
        ]);
    }

    public function test_global_search_and_client_lookup_endpoints(): void
    {
        $container = Container::create([
            'cod' => 'CONT-XYZ',
            'expediente' => 'EXP-XYZ',
        ]);

        $item = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'IMPORTADO',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12-XYZ',
            'año' => '2021',
            'codInv' => '7788',
            'status' => 'DISPONIBLE',
            'container_id' => $container->id,
            'price' => '1000.00',
        ]);

        Billing::create([
            'fecha' => now()->format('Y-m-d'),
            'hora' => '10:00',
            'partida_id' => $item->id,
            'numero_factura' => 'FAC-XYZ-77',
            'client_name' => 'TRANSPORTE XYZ C.A.',
            'client_cedula' => 'J-99887766-1',
            'client_phone' => '0412-9998877',
            'status' => 'ACTIVA',
            'precio_total' => '5.000,00',
        ]);

        $searchRes = $this->actingAs($this->superUser)->getJson(route('api.global_search', ['q' => 'XYZ']));
        $searchRes->assertStatus(200);
        $this->assertCount(1, $searchRes->json('items'));
        $this->assertCount(1, $searchRes->json('billings'));
        $this->assertCount(1, $searchRes->json('containers'));

        $clientRes = $this->actingAs($this->superUser)->getJson(route('api.clients.lookup', ['q' => '998877']));
        $clientRes->assertStatus(200);
        $clientRes->assertJsonPath('0.client_name', 'TRANSPORTE XYZ C.A.');
        $clientRes->assertJsonPath('0.client_phone', '0412-9998877');
    }

    public function test_daily_close_aggregates_active_and_annulled_bills_accurately(): void
    {
        $today = now()->format('Y-m-d');
        $motor = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'TOYOTA',
            'modelo' => '1GR',
            'año' => '2016',
            'codInv' => '8100',
            'status' => 'VENDIDO',
            'price' => '500.00',
        ]);

        Billing::create([
            'fecha' => $today,
            'hora' => '10:30',
            'partida_id' => $motor->id,
            'numero_factura' => 'FAC-DC-1',
            'client_name' => 'CLIENTE ACTIVO',
            'client_cedula' => 'V-11111111',
            'big' => '10.000,00',
            'iva' => '1.600,00',
            'precio_total' => '11.600,00',
            'value_divisa' => '100.0000',
            'divisa' => '116.00',
            'status' => 'ACTIVA',
        ]);

        Billing::create([
            'fecha' => $today,
            'hora' => '11:00',
            'partida_id' => $motor->id,
            'numero_factura' => 'FAC-DC-2',
            'client_name' => 'CLIENTE ANULADO',
            'client_cedula' => 'V-22222222',
            'big' => '5.000,00',
            'iva' => '800,00',
            'precio_total' => '5.800,00',
            'value_divisa' => '100.0000',
            'status' => 'ANULADA',
        ]);

        $response = $this->actingAs($this->superUser)->get(route('billing.daily_close', ['date' => $today]));
        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Bill/DailyClose')
            ->where('summary.active_count', 1)
            ->where('summary.annulled_count', 1)
            ->where('summary.big_bs', 10000)
            ->where('summary.iva_bs', 1600)
            ->where('summary.total_bs', 11600)
            ->has('bills', 2)
        );
    }

    public function test_inventario_show_includes_chronological_kardex_timeline_and_delayed_outflow_alert(): void
    {
        $motor = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'ISUZU',
            'modelo' => '4HK1',
            'año' => '2018',
            'codInv' => '8200',
            'status' => 'EN TALLER',
            'price' => '700.00',
        ]);

        $maint = Maintenance::create([
            'fecha' => now()->subDays(6)->format('Y-m-d'),
            'descripcion' => 'Ajuste completo',
            'tipo' => 'CORRECTIVO',
            'status' => 'EN PROCESO',
            'partida_id' => $motor->id,
            'cedula_mecanico' => 123456,
            'nombre_mecanico' => 'PEDRO',
            'apellido_mecanico' => 'PEREZ',
        ]);

        MaintenanceItem::create([
            'maintenance_id' => $maint->id,
            'type' => 'SERVICIO',
            'description' => 'Rectificación de Cigüeñal',
            'source' => 'Rectificadora Central',
            'status' => 'FUERA',
            'outflow_date' => now()->subDays(5)->format('Y-m-d'),
            'cost' => 150,
        ]);

        $showRes = $this->actingAs($this->superUser)->get(route('showInventario', $motor->id));
        $showRes->assertStatus(200);
        $showRes->assertInertia(fn ($page) => $page
            ->has('timeline', 3)
        );

        $maintRes = $this->actingAs($this->superUser)->get(route('maintenance'));
        $maintRes->assertStatus(200);
        $maintRes->assertInertia(fn ($page) => $page
            ->has('delayedOutflows', 1)
            ->where('delayedOutflows.0.description', 'Rectificación de Cigüeñal')
        );
    }

    public function test_billing_uses_registered_rate_by_default_and_respects_today_rate_from_billing_request(): void
    {
        ExchangeRate::create(['rate' => 940.0000, 'source' => 'BCV']);
        app(BcvRateService::class)->clearCache();

        $motorRegistered = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12/430 HP',
            'año' => '2020',
            'codInv' => '8301',
            'status' => 'DISPONIBLE',
            'costo' => 804.63,
            'costo_importacion_unitario' => 752716.80,
            'porcentaje_utilidad' => 30.00,
            'tasa_bcv' => 935.4819,
            'fecha_tasa_bcv' => '2026-12-04',
            'price' => '978531.84',
            'price_sale' => '1213.38',
        ]);

        // 1. Show view passes registered rate
        $this->actingAs($this->superUser)
            ->get(route('showInventario', $motorRegistered->id))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('tasa_bcv', 935.4819));

        // 2. Direct Bill/Create without request uses registered rate
        $this->actingAs($this->superUser)
            ->get(route('createBilling', $motorRegistered->id))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('tasa_bcv', 935.4819));

        // 3. BillingRequest choosing today's rate passes today's rate to Bill/Create
        $reqToday = \App\Models\BillingRequest::create([
            'partida_id' => $motorRegistered->id,
            'user_id' => $this->superUser->id,
            'quantity' => 1,
            'price' => 1213.38,
            'tasa_bcv' => 940.0000,
            'fecha_tasa_bcv' => now()->format('Y-m-d'),
            'client_name' => 'CLIENTE HOY',
            'status' => 'pending',
        ]);

        $this->actingAs($this->superUser)
            ->get(route('createBilling', ['id' => $motorRegistered->id, 'request_id' => $reqToday->id]))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('tasa_bcv', 940));

        // 4. Batch processing a request with registered rate keeps exact registered Bs. and rate
        $motorBatch = Inventario::create([
            'tipo' => 'MOTOR COMPLETO',
            'origen' => 'NACIONAL',
            'marca' => 'WEICHAI',
            'modelo' => 'WP12/430 HP',
            'año' => '2020',
            'codInv' => '8302',
            'status' => 'DISPONIBLE',
            'costo' => 804.63,
            'costo_importacion_unitario' => 752716.80,
            'porcentaje_utilidad' => 30.00,
            'tasa_bcv' => 935.4819,
            'fecha_tasa_bcv' => '2026-12-04',
            'price' => '978531.84',
            'price_sale' => '1213.38',
        ]);

        $reqRegistered = \App\Models\BillingRequest::create([
            'partida_id' => $motorBatch->id,
            'user_id' => $this->superUser->id,
            'quantity' => 1,
            'price' => 1213.38,
            'tasa_bcv' => 935.4819,
            'fecha_tasa_bcv' => '2026-12-04',
            'client_name' => 'CLIENTE REGISTRADA',
            'status' => 'pending',
        ]);

        $this->actingAs($this->superUser)
            ->post(route('billing.requests.process'), ['request_ids' => [$reqRegistered->id]])
            ->assertSessionHasNoErrors();

        $createdBill = Billing::where('partida_id', $motorBatch->id)->first();
        $this->assertNotNull($createdBill);
        $this->assertEquals('935.4819', $createdBill->value_divisa);
        $this->assertEquals('978.531,84', $createdBill->big);
    }
}
