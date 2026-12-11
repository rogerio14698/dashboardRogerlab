<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Gestión DNS de Cloudflare: todo con Http::fake, sin llamadas reales. */
class CloudflareDnsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-secreto-de-prueba-123';

    private const ZONE = 'aaaabbbbccccddddeeeeffff00001111';

    private const OTHER_ZONE = 'ffffeeeeddddccccbbbbaaaa11110000';

    private const ID = '11112222333344445555666677778888';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.cloudflare.api_token' => self::TOKEN,
            'services.cloudflare.zone_id' => self::ZONE,
            'services.cloudflare.allowed_zones' => null,
            'permissions.roles.reader' => ['cloudflare.view'],
        ]);
    }

    /** Registros DNS según $records; la consulta del nombre de zona responde aparte. */
    private function fakeCf(mixed $records): void
    {
        Http::fake([
            'api.cloudflare.com/client/v4/zones/*/dns_records*' => $records,
            'api.cloudflare.com/client/v4/zones/*' => Http::response(['success' => true, 'result' => ['id' => self::ZONE, 'name' => 'example.test']]),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function record(array $override = []): array
    {
        return array_merge(['id' => self::ID, 'type' => 'A', 'name' => 'www.example.test', 'content' => '203.0.113.7', 'ttl' => 1, 'proxied' => false], $override);
    }

    private function valid(array $override = []): array
    {
        return array_merge(['zone' => self::ZONE, 'type' => 'A', 'name' => 'www.example.test', 'content' => '203.0.113.7', 'ttl' => 300], $override);
    }

    public function test_a_viewer_can_list_but_not_create_edit_or_delete(): void
    {
        Http::fake();
        $reader = User::factory()->create(['role' => 'reader']);
        $this->actingAs($reader);

        $this->post('/domains', $this->valid())->assertForbidden();
        $this->get('/domains/'.self::ID.'/edit?zone='.self::ZONE)->assertForbidden();
        $this->put('/domains/'.self::ID, $this->valid())->assertForbidden();
        $this->delete('/domains/'.self::ID, ['zone' => self::ZONE, 'confirm' => '1'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->post('/domains', $this->valid())->assertRedirect('/login');
        $this->delete('/domains/'.self::ID)->assertRedirect('/login');
    }

    public function test_creating_a_record_sends_the_validated_payload_and_is_audited(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid(['proxied' => '1', 'ttl' => 1]))
            ->assertRedirect(route('domains.index', ['zone' => self::ZONE]))
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/zones/'.self::ZONE.'/dns_records')
            && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $r['type'] === 'A' && $r['ttl'] === 1 && $r['proxied'] === true && ! isset($r['zone']));
        $this->assertDatabaseHas('activity_logs', ['action' => 'cloudflare.dns.create', 'result' => 'success']);
        $this->assertStringNotContainsString(self::TOKEN, json_encode(ActivityLog::all()->toArray()));
    }

    public function test_invalid_input_is_rejected_without_calling_cloudflare(): void
    {
        Http::fake();
        $this->actingAs($this->admin());

        $invalid = [
            ['content' => 'no-es-ip'],
            ['type' => 'AAAA', 'content' => '203.0.113.7'],
            ['type' => 'SRV'],
            ['name' => 'bad name; rm -rf'],
            ['ttl' => 30],
            ['ttl' => 100000],
            ['type' => 'TXT', 'content' => 'v=spf1', 'proxied' => '1'],
            ['type' => 'MX', 'content' => 'mail.example.test'],
            ['zone' => self::OTHER_ZONE],
            ['type' => 'CNAME', 'content' => 'not a host'],
        ];

        foreach ($invalid as $override) {
            $this->post('/domains', $this->valid($override))->assertSessionHasErrors();
        }

        Http::assertNothingSent();
    }

    public function test_mx_and_txt_and_cname_records_are_accepted(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid(['type' => 'MX', 'content' => 'mail.example.test', 'priority' => 10]))->assertSessionHasNoErrors();
        $this->post('/domains', $this->valid(['type' => 'TXT', 'content' => 'v=spf1 include:_spf.example.test ~all']))->assertSessionHasNoErrors();
        $this->post('/domains', $this->valid(['type' => 'CNAME', 'content' => 'target.example.test', 'proxied' => '1', 'ttl' => 1]))->assertSessionHasNoErrors();

        Http::assertSentCount(4); // nombre de zona (cacheado) + 3 altas
    }

    public function test_a_failed_cloudflare_response_is_never_reported_as_success(): void
    {
        $this->fakeCf(Http::response(['success' => false, 'errors' => [['message' => 'Record already exists.']]], 400));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid())
            ->assertSessionHas('error')->assertSessionMissing('success');
        $this->assertDatabaseHas('activity_logs', ['action' => 'cloudflare.dns.create', 'result' => 'failed']);
    }

    public function test_a_200_without_success_flag_is_not_trusted(): void
    {
        $this->fakeCf(Http::response(['result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid())->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_a_timeout_is_reported_without_internal_details(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid())->assertSessionHas('error', 'No se ha podido conectar con Cloudflare.');
    }

    public function test_updating_sends_only_the_changed_fields_with_patch_and_audits_attempt_and_result(): void
    {
        $this->fakeCf(Http::sequence()
            ->push(['success' => true, 'result' => $this->record()])
            ->push(['success' => true, 'result' => $this->record(['content' => '203.0.113.9'])]));
        $this->actingAs($this->admin());

        $this->put('/domains/'.self::ID, $this->valid(['content' => '203.0.113.9', 'ttl' => 1]))->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_ends_with($r->url(), '/dns_records/'.self::ID)
            && $r->data() === ['content' => '203.0.113.9']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
        $this->assertSame(['attempt', 'success'], ActivityLog::orderBy('id')->pluck('result')->all());
    }

    public function test_an_update_without_changes_does_not_call_cloudflare_again(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->put('/domains/'.self::ID, $this->valid(['ttl' => 1]))->assertSessionHas('success', 'No había cambios que guardar.');

        Http::assertNotSent(fn (Request $r) => in_array($r->method(), ['PATCH', 'PUT'], true));
    }

    public function test_the_record_type_cannot_be_changed_and_unsupported_types_are_not_editable(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record(['type' => 'CAA', 'content' => '0 issue "ca.example.test"'])]));
        $this->actingAs($this->admin());

        $this->get('/domains/'.self::ID.'/edit?zone='.self::ZONE)->assertRedirect(route('domains.index', ['zone' => self::ZONE]))->assertSessionHas('error');
        $this->put('/domains/'.self::ID, $this->valid(['type' => 'A']))->assertSessionHas('error');

        Http::assertNotSent(fn (Request $r) => in_array($r->method(), ['PATCH', 'PUT'], true));
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_changing_the_type_of_an_existing_record_is_rejected_without_writing(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->put('/domains/'.self::ID, $this->valid(['type' => 'CNAME', 'content' => 'x.example.test']))
            ->assertSessionHas('error', 'El tipo de un registro no se puede cambiar: elimina el registro y crea uno nuevo.');

        Http::assertNotSent(fn (Request $r) => in_array($r->method(), ['PATCH', 'PUT'], true));
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_the_list_offers_edit_only_for_supported_types(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => [
            $this->record(['id' => str_repeat('a', 32), 'type' => 'CAA', 'name' => 'caa.example.test', 'content' => '0 issue "x"']),
            $this->record(),
        ]]));
        $this->actingAs($this->admin());

        $html = $this->get('/domains')->assertOk()->getContent();

        $this->assertStringContainsString('/domains/'.self::ID.'/edit', $html);
        $this->assertStringNotContainsString('/domains/'.str_repeat('a', 32).'/edit', $html);
    }

    public function test_a_name_outside_the_zone_and_proxy_with_a_custom_ttl_are_rejected_before_writing(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->post('/domains', $this->valid(['name' => 'www.otro-dominio.test']))->assertSessionHas('error');
        $this->post('/domains', $this->valid(['proxied' => '1', 'ttl' => 300]))->assertSessionHasErrors('ttl');
        $this->post('/domains', $this->valid(['name' => 'www', 'proxied' => '1', 'ttl' => 1]))->assertSessionHas('success');

        Http::assertSentCount(2); // zona + alta del último; los dos primeros no escriben
        $this->assertSame(['attempt', 'success'], ActivityLog::orderBy('id')->pluck('result')->all());
    }

    public function test_if_the_audit_cannot_be_written_nothing_is_sent_to_cloudflare(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->post('/domains', $this->valid())->assertSessionHas('error', 'No se puede registrar la auditoría: la operación se ha cancelado.');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }
    public function test_deleting_without_or_with_a_wrong_confirmation_never_reaches_the_delete_endpoint(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        // Petición directa con el antiguo campo oculto: no basta.
        $this->delete('/domains/'.self::ID, ['zone' => self::ZONE, 'confirm' => '1'])->assertSessionHasErrors('confirm_name');
        $this->delete('/domains/'.self::ID, ['zone' => self::ZONE])->assertSessionHasErrors('confirm_name');
        $this->delete('/domains/'.self::ID, ['zone' => self::OTHER_ZONE, 'confirm_name' => 'www.example.test'])->assertSessionHasErrors('zone');
        Http::assertNothingSent();

        // Nombre incorrecto: se consulta el registro real pero no se borra.
        $this->delete('/domains/'.self::ID, ['zone' => self::ZONE, 'confirm_name' => 'otro.example.test'])
            ->assertRedirect(route('domains.confirm-delete', [self::ID, 'zone' => self::ZONE]))->assertSessionHas('error');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_the_confirmation_page_shows_the_real_record_and_changes_nothing(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->get('/domains/'.self::ID.'/delete?zone='.self::ZONE)->assertOk()
            ->assertSee('www.example.test')->assertSee('escribe el nombre exacto')->assertDontSee('name="confirm"', false);
        $this->get('/domains/'.self::ID.'/delete?zone='.self::OTHER_ZONE)->assertNotFound();
        $this->get('/domains/zz/delete?zone='.self::ZONE)->assertNotFound();

        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    public function test_the_list_links_to_the_confirmation_page_instead_of_embedding_a_delete_form(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => [$this->record()]]));
        $this->actingAs($this->admin());

        $html = $this->get('/domains')->assertOk()->getContent();

        $this->assertStringContainsString('/domains/'.self::ID.'/delete', $html);
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $html);
    }

    public function test_deleting_with_the_typed_name_only_succeeds_when_cloudflare_confirms_it(): void
    {
        Http::fake([
            'api.cloudflare.com/*' => Http::sequence()
                ->push(['success' => true, 'result' => $this->record()])
                ->push(['success' => true, 'result' => ['id' => self::ID]])
                ->push(['success' => true, 'result' => $this->record()])
                ->push(['success' => true, 'result' => []]),
        ]);
        $this->actingAs($this->admin());
        $payload = ['zone' => self::ZONE, 'confirm_name' => ' WWW.Example.test '];

        $this->delete('/domains/'.self::ID, $payload)->assertSessionHas('success');
        $this->assertSame(['attempt', 'success'], ActivityLog::orderBy('id')->pluck('result')->all());

        $this->delete('/domains/'.self::ID, $payload)->assertSessionHas('error');
        $this->assertSame(['attempt', 'success', 'attempt', 'failed'], ActivityLog::orderBy('id')->pluck('result')->all());
    }

    public function test_a_viewer_style_user_without_manage_cannot_reach_the_delete_flow(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create(['role' => 'reader']));

        $this->get('/domains/'.self::ID.'/delete?zone='.self::ZONE)->assertForbidden();
        $this->delete('/domains/'.self::ID, ['zone' => self::ZONE, 'confirm_name' => 'www.example.test'])->assertForbidden();
        Http::assertNothingSent();
    }

    /** Cambios semánticos: registro actual de Cloudflare frente a lo que envía el formulario. */
    private function updateAndCountPatches(array $current, array $form): ?array
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeCf(Http::sequence()
            ->push(['success' => true, 'result' => $current])
            ->push(['success' => true, 'result' => $current]));
        $this->actingAs($this->admin());
        $this->put('/domains/'.self::ID, $this->valid($form + ['type' => $current['type']]))->assertSessionHas('success');

        $sent = null;
        Http::assertSent(function (Request $r) use (&$sent) {
            if ($r->method() === 'PATCH') {
                $sent = $r->data();
            }

            return true;
        });

        return $sent;
    }

    public function test_equivalent_values_do_not_produce_a_patch(): void
    {
        // Nombre relativo, mayúsculas y TTL igual.
        $this->assertNull($this->updateAndCountPatches($this->record(), ['name' => 'WWW', 'ttl' => 1]));
        // Nombre en mayúsculas como FQDN.
        $this->assertNull($this->updateAndCountPatches($this->record(), ['name' => 'WWW.Example.TEST', 'ttl' => 1]));
        // IPv6 comprimida frente a expandida.
        $this->assertNull($this->updateAndCountPatches($this->record(['type' => 'AAAA', 'content' => '2001:db8::1']), ['content' => '2001:0db8:0000:0000:0000:0000:0000:0001', 'ttl' => 1]));
        // CNAME y MX: mayúsculas y punto final.
        $this->assertNull($this->updateAndCountPatches($this->record(['type' => 'CNAME', 'content' => 'target.example.test']), ['content' => 'TARGET.example.test.', 'ttl' => 1]));
    }

    public function test_txt_quotes_returned_by_the_api_are_not_added_or_removed_and_real_changes_are_sent_as_typed(): void
    {
        $quoted = $this->record(['type' => 'TXT', 'content' => '"v=spf1 -all"']);

        // Sin cambios: igual con comillas y sin ellas (la API ya devolvía el valor entrecomillado).
        $this->assertNull($this->updateAndCountPatches($quoted, ['content' => '"v=spf1 -all"', 'ttl' => 1]));
        $this->assertNull($this->updateAndCountPatches($quoted, ['content' => 'v=spf1 -all', 'ttl' => 1]));

        // Cambio real: se envía exactamente lo escrito, sin añadir ni quitar comillas.
        $this->assertSame(['content' => '"v=spf1 ~all"'], $this->updateAndCountPatches($quoted, ['content' => '"v=spf1 ~all"', 'ttl' => 1]));
        $this->assertSame(['content' => 'v=spf1 ~all'], $this->updateAndCountPatches($quoted, ['content' => 'v=spf1 ~all', 'ttl' => 1]));

        // Unas comillas escritas sobre un valor sin comillas sí cuentan como cambio (no se asume equivalencia).
        $this->assertSame(['content' => '"abc"'], $this->updateAndCountPatches($this->record(['type' => 'TXT', 'content' => 'abc']), ['content' => '"abc"', 'ttl' => 1]));
    }

    public function test_only_the_really_modified_fields_are_patched_and_the_typed_name_is_sent_unchanged(): void
    {
        $sent = $this->updateAndCountPatches($this->record(), ['name' => 'WWW', 'content' => '203.0.113.99', 'ttl' => 600]);

        $this->assertSame(['content' => '203.0.113.99', 'ttl' => 600], $sent);
    }
    public function test_record_ids_must_be_well_formed_and_zones_must_be_allowed(): void
    {
        Http::fake();
        $this->actingAs($this->admin());

        $this->delete('/domains/..%2F..%2Fzones', ['zone' => self::ZONE, 'confirm' => '1'])->assertNotFound();
        $this->get('/domains/not-an-id/edit?zone='.self::ZONE)->assertNotFound();
        $this->get('/domains/'.self::ID.'/edit?zone='.self::OTHER_ZONE)->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_listing_requests_the_selected_page_of_an_allowed_zone_only(): void
    {
        config(['services.cloudflare.allowed_zones' => self::ZONE.','.self::OTHER_ZONE]);
        $this->fakeCf(Http::response(['success' => true, 'result' => [$this->record()], 'result_info' => ['page' => 2, 'total_pages' => 3, 'total_count' => 120]]));
        $this->actingAs($this->admin());

        $this->get('/domains?zone='.self::OTHER_ZONE.'&page=2')->assertOk()
            ->assertSee('Página 2 de 3')->assertSee('www.example.test')->assertDontSee(self::TOKEN);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/zones/'.self::OTHER_ZONE.'/') && $r['page'] == 2);

        Http::fake();
        $this->get('/domains?zone=intruso123')->assertOk();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/zones/'.self::ZONE.'/'));
    }

    public function test_edit_form_loads_the_current_record(): void
    {
        $this->fakeCf(Http::response(['success' => true, 'result' => $this->record()]));
        $this->actingAs($this->admin());

        $this->get('/domains/'.self::ID.'/edit?zone='.self::ZONE)->assertOk()->assertSee('203.0.113.7')->assertSee('Guardar cambios');
    }
}
