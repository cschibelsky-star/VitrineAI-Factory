<?php

namespace App\Http\Controllers;

use App\Models\FactoryMission;
use App\Services\FactoryCodexCandidateContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Narrow receipt only; no handoff execution, no independent QA or deploy. */
final class FactoryCodexCandidateController extends Controller
{
    public function store(Request $request, FactoryCodexCandidateContract $contract): JsonResponse
    {
        // This candidate is intentionally impossible to activate on HML/production.
        if (! app()->environment('testing') || config('factory_codex.candidate_receipt_enabled') !== true) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $expected = config('factory_codex.candidate_receipt_token');
        if (! is_string($expected) || strlen($expected) < 32) {
            return response()->json(['error' => 'integration_not_configured'], 503);
        }
        $provided = $request->bearerToken();
        if (! is_string($provided) || ! hash_equals($expected, $provided)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }
        if (! $request->isJson()) {
            return response()->json(['error' => 'unsupported_media_type'], 415);
        }
        $raw = $request->getContent();
        if (strlen($raw) > 200000) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        try {
            $package = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($package)) {
                throw new InvalidArgumentException('invalid_candidate_package');
            }
            $validated = $contract->validate($package);
        } catch (InvalidArgumentException|JsonException) {
            return response()->json(['error' => 'invalid_candidate_package'], 422);
        }

        $result = DB::transaction(function () use ($validated) {
            $table = DB::table('factory_codex_candidate_receipts');
            $id = $validated['source_mission_id'];
            // Unique source ID + transaction: duplicate requests do not generate new missions.
            $inserted = $table->insertOrIgnore([
                'source_mission_id' => $id,
                'request_sha256' => $validated['request_sha256'],
                'patch_sha256' => $validated['patch_sha256'],
                'package_sha256' => $validated['package_sha256'],
                'package' => json_encode($validated['package'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('factory_codex_candidate_receipts')->where('source_mission_id', $id)->first();
            if (! $receipt) {
                throw new RuntimeException('receipt_unavailable');
            }
            if (! hash_equals($receipt->package_sha256, $validated['package_sha256'])) {
                return ['conflict' => true];
            }
            if ($inserted === 1) {
                // Reuse canonical mission model. No steps, no runner, no patch application.
                $mission = FactoryMission::create([
                    'title' => 'Codex candidate receipt '.$id,
                    'objective' => 'Isolated technical receipt; separate Factory review required.',
                    'status' => 'planned',
                    'mission_dna' => [
                        'source' => 'escritorio-devops-factory',
                        'source_mission_id' => $id,
                        'request_sha256' => $validated['request_sha256'],
                        'patch_sha256' => $validated['patch_sha256'],
                        'package_sha256' => $validated['package_sha256'],
                        'receipt_only' => true,
                        'independent_qa_verified' => false,
                    ],
                ]);
                DB::table('factory_codex_candidate_receipts')->where('id', $receipt->id)
                    ->update(['factory_mission_id' => $mission->id, 'updated_at' => now()]);
                $receipt->factory_mission_id = $mission->id;
            }
            if (! $receipt->factory_mission_id) {
                throw new RuntimeException('receipt_incomplete');
            }
            return [
                'new' => $inserted === 1,
                'ack' => [
                    'schema' => 'factory.codex_candidate_receipt.v1',
                    'source_mission_id' => $id,
                    'factory_mission_id' => $receipt->factory_mission_id,
                    'request_sha256' => $receipt->request_sha256,
                    'patch_sha256' => $receipt->patch_sha256,
                    'package_sha256' => $receipt->package_sha256,
                    'status' => 'accepted_for_review',
                    'independent_qa_verified' => false,
                    'patch_applied' => false,
                    'dispatched' => false,
                    'deploy_authorized' => false,
                ],
            ];
        }, 3);
        if ($result['conflict'] ?? false) {
            return response()->json(['error' => 'idempotency_conflict'], 409);
        }
        return response()->json($result['ack'], $result['new'] ? 201 : 200);
    }
}
