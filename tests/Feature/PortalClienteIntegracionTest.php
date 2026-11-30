<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PortalClienteIntegracionTest extends TestCase
{
    // Esquema mínimo aislado. Nunca modifica Supabase ni ejecuta migrate:fresh.
    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('Esta prueba requiere SQLite :memory:.');
        }
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('La conexión efectiva no es SQLite :memory:.');
        }
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('correo'); $t->boolean('activo')->default(true); $t->timestamp('eliminado_en')->nullable();
        });
        Schema::create('establecimientos', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->boolean('activo')->default(true); $t->timestamp('eliminado_en')->nullable();
        });
        Schema::create('usuarios_establecimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('usuario_id'); $t->unsignedBigInteger('establecimiento_id'); $t->string('rol'); $t->boolean('activo')->default(true);
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('establecimiento_id'); $t->unsignedBigInteger('usuario_id')->nullable(); $t->string('nombre'); $t->string('correo')->nullable(); $t->timestamp('eliminado_en')->nullable(); $t->timestamp('creado_en')->nullable(); $t->timestamp('actualizado_en')->nullable();
        });
        Schema::create('equipos', function (Blueprint $t) {
            $t->id(); $t->string('nombre')->nullable(); $t->string('marca')->nullable(); $t->string('modelo')->nullable(); $t->timestamp('eliminado_en')->nullable();
        });
        Schema::create('ordenes_servicio', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('establecimiento_id'); $t->unsignedBigInteger('cliente_id'); $t->unsignedBigInteger('equipo_id'); $t->unsignedBigInteger('tecnico_membresia_id')->nullable(); $t->string('folio')->unique(); $t->string('estado'); $t->string('problema_reportado'); $t->timestamp('fecha_ingreso'); $t->timestamp('fecha_estimada')->nullable(); $t->timestamp('fecha_entrega')->nullable();
        });
        Schema::create('seguimientos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->string('estado'); $t->string('descripcion'); $t->boolean('visible_cliente'); $t->timestamp('creado_en');
        });
        Schema::create('evidencias', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('orden_id'); $t->unsignedBigInteger('seguimiento_id')->nullable(); $t->string('tipo_mime'); $t->unsignedBigInteger('tamano_bytes'); $t->string('descripcion'); $t->string('ruta_archivo'); $t->boolean('visible_cliente'); $t->timestamp('creado_en');
        });
        DB::table('usuarios')->insert([
            ['id'=>1,'nombre'=>'Cliente A','correo'=>'a@example.test'],
            ['id'=>2,'nombre'=>'Cliente B','correo'=>'b@example.test'],
            ['id'=>3,'nombre'=>'Administrador','correo'=>'admin@example.test'],
            ['id'=>4,'nombre'=>'Técnico','correo'=>'tecnico@example.test'],
            ['id'=>5,'nombre'=>'Cliente C','correo'=>'c@example.test'],
        ]);
        DB::table('establecimientos')->insert([['id'=>1,'nombre'=>'Taller A'],['id'=>2,'nombre'=>'Taller B']]);
        DB::table('usuarios_establecimientos')->insert([
            ['id'=>1,'usuario_id'=>3,'establecimiento_id'=>1,'rol'=>'administrador'],
            ['id'=>2,'usuario_id'=>4,'establecimiento_id'=>1,'rol'=>'tecnico'],
        ]);
        DB::table('clientes')->insert([
            ['id'=>1,'establecimiento_id'=>1,'usuario_id'=>1,'nombre'=>'Cliente A','correo'=>'a@example.test'],
            ['id'=>2,'establecimiento_id'=>1,'usuario_id'=>2,'nombre'=>'Cliente B','correo'=>'b@example.test'],
            ['id'=>3,'establecimiento_id'=>1,'usuario_id'=>null,'nombre'=>'Cliente C','correo'=>'c@example.test'],
            ['id'=>4,'establecimiento_id'=>2,'usuario_id'=>null,'nombre'=>'Cliente C','correo'=>'c@example.test'],
        ]);
        DB::table('equipos')->insert(['id'=>1,'nombre'=>'Laptop','marca'=>'HP','modelo'=>'Prueba']);
        for ($i=1;$i<=23;$i++) {
            DB::table('ordenes_servicio')->insert([
                'id'=>$i, 'establecimiento_id'=>1, 'cliente_id'=>$i===22?2:($i===23?3:1), 'equipo_id'=>1,
                'folio'=>'RH-PRUEBA-'.$i, 'estado'=>'recibido', 'problema_reportado'=>'Prueba', 'fecha_ingreso'=>'2026-01-01 12:00:00',
            ]);
        }
        DB::table('seguimientos')->insert([
            ['id'=>1,'orden_id'=>1,'estado'=>'recibido','descripcion'=>'Visible','visible_cliente'=>true,'creado_en'=>now()],
            ['id'=>2,'orden_id'=>1,'estado'=>'recibido','descripcion'=>'Interno','visible_cliente'=>false,'creado_en'=>now()],
        ]);
        DB::table('evidencias')->insert([
            ['id'=>1,'orden_id'=>1,'seguimiento_id'=>1,'tipo_mime'=>'image/png','tamano_bytes'=>10,'descripcion'=>'Visible','ruta_archivo'=>'visible.png','visible_cliente'=>true,'creado_en'=>now()],
            ['id'=>2,'orden_id'=>1,'seguimiento_id'=>2,'tipo_mime'=>'image/png','tamano_bytes'=>10,'descripcion'=>'Interna','ruta_archivo'=>'interna.png','visible_cliente'=>true,'creado_en'=>now()],
            ['id'=>3,'orden_id'=>1,'seguimiento_id'=>null,'tipo_mime'=>'image/png','tamano_bytes'=>10,'descripcion'=>'Privada','ruta_archivo'=>'privada.png','visible_cliente'=>false,'creado_en'=>now()],
        ]);
    }

    private function como(int $id): void
    {
        Sanctum::actingAs(Usuario::findOrFail($id));
    }

    public function test_busqueda_por_folio_requiere_autenticacion(): void
    {
        $this->getJson('/api/portal/ordenes/folio/RH-PRUEBA-1')->assertUnauthorized();
    }

    public function test_cliente_busca_folio_fuera_de_primera_pagina_y_no_ve_orden_ajena(): void
    {
        $this->como(1);
        $this->getJson('/api/portal/ordenes')->assertOk()->assertJsonPath('total',21)->assertJsonCount(20,'data')->assertJsonMissing(['folio'=>'RH-PRUEBA-1']);
        $this->getJson('/api/portal/ordenes?page=2')->assertOk()->assertJsonPath('data.0.folio','RH-PRUEBA-1');
        $this->getJson('/api/portal/ordenes/folio/rh-prueba-1')->assertOk()->assertJsonPath('id',1)->assertJsonPath('establecimiento_nombre','Taller A');
        $this->getJson('/api/portal/ordenes/folio/RH-PRUEBA-22')->assertNotFound();
        $this->getJson('/api/portal/ordenes/22')->assertNotFound();
    }

    public function test_solo_se_muestran_y_descargan_evidencias_autorizadas(): void
    {
        $this->como(1);
        Storage::fake('evidencias');
        Storage::disk('evidencias')->put('visible.png','archivo de prueba');
        $this->getJson('/api/portal/ordenes/1/seguimientos')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id',1);
        $this->getJson('/api/portal/ordenes/1/evidencias')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id',1)->assertJsonMissingPath('0.ruta_archivo');
        $this->get('/api/portal/ordenes/1/evidencias/1/archivo')->assertOk()->assertDownload('visible.png');
        $this->getJson('/api/portal/ordenes/1/evidencias/2/archivo')->assertNotFound();
        $this->getJson('/api/portal/ordenes/1/evidencias/3/archivo')->assertNotFound();
        $this->getJson('/api/portal/ordenes/22/evidencias/1/archivo')->assertNotFound();
    }

    public function test_vinculacion_explicita_y_revocacion(): void
    {
        $this->como(3);
        $ruta = '/api/establecimientos/1/clientes/3/cuenta';
        $datos = ['usuario_id'=>5,'correo'=>'c@example.test','identidad_confirmada'=>true];
        $this->putJson($ruta,[...$datos,'identidad_confirmada'=>false])->assertUnprocessable();
        $this->putJson($ruta,[...$datos,'correo'=>'a@example.test'])->assertUnprocessable();
        $this->putJson('/api/establecimientos/1/clientes/4/cuenta',$datos)->assertNotFound();
        $this->putJson($ruta,$datos)->assertOk()->assertJsonPath('usuario_id',5);
        $this->assertDatabaseHas('clientes',['id'=>3,'usuario_id'=>5]);
        $this->como(5);
        $this->getJson('/api/portal/ordenes/folio/RH-PRUEBA-23')->assertOk();
        $this->como(3);
        $this->deleteJson($ruta)->assertNoContent();
        $this->como(5);
        $this->getJson('/api/portal/ordenes/folio/RH-PRUEBA-23')->assertNotFound();
    }

    public function test_vista_previa_es_solo_para_personal_autorizado_y_filtra_visibilidad(): void
    {
        $ruta = '/api/establecimientos/1/ordenes/1/vista-cliente';
        $this->como(1);
        $this->getJson($ruta)->assertNotFound();
        $this->como(4);
        $this->getJson($ruta)->assertNotFound();
        $this->putJson('/api/establecimientos/1/clientes/3/cuenta',['usuario_id'=>5,'correo'=>'c@example.test','identidad_confirmada'=>true])->assertForbidden();
        $this->como(3);
        $this->getJson($ruta)->assertOk()->assertJsonCount(1,'seguimientos')->assertJsonCount(1,'evidencias')->assertJsonMissingPath('diagnosticos');
    }
}
