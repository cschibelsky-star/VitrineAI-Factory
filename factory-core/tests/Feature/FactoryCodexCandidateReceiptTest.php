<?php

namespace Tests\Feature;

use App\Models\FactoryMission;
use App\Services\FactoryMissionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class FactoryCodexCandidateReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/devops/factory/candidates';

    private function package(): array
    {
        // Exported by the unchanged 012 bridge with a documented test verifier/reviewer fixture.
        return json_decode(file_get_contents(base_path('tests/Fixtures/dev001-codex-package.json')), true, 16, JSON_THROW_ON_ERROR);
    }

    private function enableReceipt(): array
    {
        config(['factory_codex.candidate_receipt_enabled' => true,
            'factory_codex.candidate_receipt_token' => str_repeat('X', 40)]);
        return ['Authorization' => 'Bearer '.str_repeat('X', 40)];
    }

    public function test_disabled_unconfigured_and_unauthorized_requests_do_not_create_missions(): void
    {
        config(['factory_codex.candidate_receipt_enabled' => false]);
        $this->postJson(self::URL, $this->package())->assertNotFound();
        config(['factory_codex.candidate_receipt_enabled' => true, 'factory_codex.candidate_receipt_token' => null]);
        $this->postJson(self::URL, $this->package())->assertStatus(503);
        $this->enableReceipt();
        $this->postJson(self::URL, $this->package())->assertUnauthorized();
        $this->postJson(self::URL, $this->package(), ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 0);
        $this->assertDatabaseCount('factory_missions', 0);
    }

    public function test_synthetic_package_receipt_reuses_native_mission_and_never_executes(): void
    {
        Storage::fake('local');
        $this->mock(FactoryMissionRunner::class)->shouldReceive('run')->never();
        $headers = $this->enableReceipt();
        $package = $this->package();
        $response = $this->postJson(self::URL, $package, $headers)->assertCreated()
            ->assertJsonPath('schema', 'factory.codex_candidate_receipt.v1')
            ->assertJsonPath('source_mission_id', $package['candidate']['missionId'])
            ->assertJsonPath('patch_sha256', $package['candidate']['patchSha256'])
            ->assertJsonPath('request_sha256', $package['candidate']['requestHash'])
            ->assertJsonPath('status', 'accepted_for_review')
            ->assertJsonPath('independent_qa_verified', false)
            ->assertJsonPath('patch_applied', false)
            ->assertJsonPath('dispatched', false)
            ->assertJsonPath('deploy_authorized', false);
        $id = $response->json('factory_mission_id');
        $mission = FactoryMission::findOrFail($id);
        $this->assertSame('planned', $mission->status);
        $this->assertTrue($mission->mission_dna['receipt_only']);
        $this->assertSame(0, $mission->steps()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('factory_missions', 1);
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 1);
        $this->assertSame($package['patch'], json_decode(DB::table('factory_codex_candidate_receipts')->first()->package, true)['patch']);
        // Same logical object with different key order returns identical persisted receipt.
        $this->postJson(self::URL, array_reverse($package, true), $headers)
            ->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('factory_missions', 1);
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 1);
        // Existing VIA read-only endpoint remains usable; receipt is not completed or independently QA approved.
        config(['factory_via.read_token' => str_repeat('Y', 40)]);
        $this->getJson('/api/via/factory/missions/'.$id, ['Authorization' => 'Bearer '.str_repeat('Y', 40)])
            ->assertOk()->assertJsonPath('mission.status', 'planned')
            ->assertJsonPath('mission.artifact_gate_passed', false)
            ->assertJsonPath('mission.independent_qa_verified', false)
            ->assertJsonPath('read_only', true);
    }

    public function test_modified_patch_and_invalid_flags_are_denied_before_persistence(): void
    {
        $headers = $this->enableReceipt();
        $p = $this->package(); $p['patch'] .= 'changed';
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['candidate']['deployAuthorized'] = true;
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['candidate']['status'] = 'awaiting_review';
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['targetRepository'] = 'unapproved/repo';
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['candidate']['verification']['isolation'] = 'none';
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['candidate']['verification']['exitCode'] = 1;
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['dispatched'] = true;
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $p = $this->package(); $p['unexpected'] = true;
        $this->postJson(self::URL, $p, $headers)->assertStatus(422);
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 0);
        $this->assertDatabaseCount('factory_missions', 0);
    }

    public function test_conflicting_valid_package_for_same_mission_is_rejected(): void
    {
        $headers = $this->enableReceipt();
        $p = $this->package();
        $this->postJson(self::URL, $p, $headers)->assertCreated();
        $p['candidate']['requestHash'] = str_repeat('a', 64);
        $this->postJson(self::URL, $p, $headers)->assertStatus(409)->assertJsonPath('error', 'idempotency_conflict');
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 1);
        $this->assertDatabaseCount('factory_missions', 1);
    }

    public function test_environment_guard_denies_even_when_configured(): void
    {
        $headers = $this->enableReceipt();
        $original = $this->app->environment();
        try {
            $this->app->instance('env', 'production');
            $this->postJson(self::URL, $this->package(), $headers)->assertNotFound();
        } finally {
            $this->app->instance('env', $original);
        }
        $this->assertDatabaseCount('factory_codex_candidate_receipts', 0);
    }
}
