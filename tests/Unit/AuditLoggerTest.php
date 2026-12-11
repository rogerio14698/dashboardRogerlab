<?php

namespace Tests\Unit;

use App\Domain\Audit\AuditLogger;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_the_acting_user_and_redacts_secrets_recursively(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);

        app(AuditLogger::class)->record('cloudflare.record.create', 'a.example.test', 'success', [
            'type' => 'A',
            'api_token' => 'super-secreto',
            'nested' => ['Authorization' => 'Bearer x', 'ok' => 'visible'],
            'consumer_key' => 'ck',
        ]);

        $log = ActivityLog::first();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('cloudflare.record.create', $log->action);
        $this->assertSame('[redacted]', $log->context['api_token']);
        $this->assertSame('[redacted]', $log->context['nested']['Authorization']);
        $this->assertSame('[redacted]', $log->context['consumer_key']);
        $this->assertSame('visible', $log->context['nested']['ok']);
        $this->assertSame('A', $log->context['type']);
        $this->assertStringNotContainsString('super-secreto', json_encode(ActivityLog::all()));
    }

    public function test_an_audit_failure_never_breaks_the_caller(): void
    {
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->assertNull(app(AuditLogger::class)->record('x'));
    }

    public function test_audit_rows_cannot_be_modified_or_deleted_through_the_model(): void
    {
        $log = app(AuditLogger::class)->record('x.y', 't');

        try {
            $log->update(['result' => 'failed']);
            $this->fail('Debería impedir la modificación.');
        } catch (\LogicException) {
        }
        try {
            $log->delete();
            $this->fail('Debería impedir el borrado.');
        } catch (\LogicException) {
        }

        $this->assertSame('success', ActivityLog::first()->result);
    }

    public function test_attempt_is_strict_and_the_outcome_links_to_it(): void
    {
        $audit = app(AuditLogger::class);
        $attempt = $audit->attempt('a.b', 'target', ['api_token' => 's']);
        $outcome = $audit->record('a.b', 'target', AuditLogger::FAILED, [], null, $attempt);

        $this->assertSame('attempt', $attempt->result);
        $this->assertSame($attempt->id, $outcome->context['attempt_id']);
        $this->assertSame('[redacted]', $attempt->context['api_token']);

        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->expectException(\App\Domain\Audit\AuditUnavailableException::class);
        $audit->attempt('a.b');
    }

    public function test_recording_an_outcome_never_throws_if_the_audit_is_down(): void
    {
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->assertNull(app(AuditLogger::class)->record('a.b'));
    }}
