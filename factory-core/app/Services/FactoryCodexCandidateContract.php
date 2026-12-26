<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Contract boundary for the reviewed 012 candidate. Accepts an opaque patch;
 * it never executes, applies, infers or trusts caller-supplied QA as independent.
 */
final class FactoryCodexCandidateContract
{
    private const TARGET = 'cschibelsky-star/escritorio-devops-factory';

    public function validate(array $package): array
    {
        $this->keys($package, ['schema', 'candidate', 'targetRepository', 'requiresFactoryAcceptance', 'dispatched', 'patch']);
        $this->require($package['schema'] === 'team.factory_candidate_package.v1'
            && $package['targetRepository'] === self::TARGET
            && $package['requiresFactoryAcceptance'] === true && $package['dispatched'] === false
            && is_array($package['candidate']) && is_string($package['patch'])
            && trim($package['patch']) !== '' && strlen($package['patch']) <= 90000);
        $candidate = $package['candidate'];
        $this->keys($candidate, ['schema', 'missionId', 'requestHash', 'baseCommit', 'patchSha256', 'status',
            'verification', 'reviewedAt', 'provenance', 'inferenceVerified', 'externalDispatch', 'mergeAuthorized', 'deployAuthorized']);
        $this->require($candidate['schema'] === 'team.codex_candidate.v1'
            && is_string($candidate['missionId']) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $candidate['missionId']) === 1
            && $this->hash($candidate['requestHash']) && $this->hash($candidate['patchSha256'])
            && is_string($candidate['baseCommit']) && preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $candidate['baseCommit']) === 1
            && $candidate['status'] === 'reviewed_candidate'
            && $candidate['provenance'] === 'operator_supplied_unverified_codex_origin'
            && $candidate['inferenceVerified'] === false && $candidate['externalDispatch'] === false
            && $candidate['mergeAuthorized'] === false && $candidate['deployAuthorized'] === false
            && is_array($candidate['verification'])
            && is_string($candidate['reviewedAt'])
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $candidate['reviewedAt']) === 1);
        $reviewed = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $candidate['reviewedAt'], new \DateTimeZone('UTC'));
        $this->require($reviewed !== false && $reviewed->format('Y-m-d\TH:i:s.v\Z') === $candidate['reviewedAt']);
        $verification = $candidate['verification'];
        $this->keys($verification, ['status', 'isolation', 'patchSha256', 'stdoutSha256', 'stderrSha256', 'appliedToWorkspace', 'exitCode']);
        $this->require($verification['status'] === 'passed' && $verification['isolation'] === 'bubblewrap'
            && $verification['appliedToWorkspace'] === false && $verification['exitCode'] === 0
            && $this->hash($verification['stdoutSha256']) && $this->hash($verification['stderrSha256'])
            && $candidate['patchSha256'] === $verification['patchSha256']
            && hash_equals($candidate['patchSha256'], hash('sha256', $package['patch'])));
        // Stable hash for idempotent replay independent of JSON object key ordering.
        $canonical = $this->sorted($package);
        return [
            'source_mission_id' => $candidate['missionId'],
            'request_sha256' => $candidate['requestHash'],
            'patch_sha256' => $candidate['patchSha256'],
            'package_sha256' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'package' => $canonical,
        ];
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new InvalidArgumentException('invalid_candidate_package');
        }
    }

    private function keys(array $object, array $keys): void
    {
        $actual = array_keys($object);
        sort($actual);
        sort($keys);
        $this->require($actual === $keys);
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function sorted(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->sorted($item);
            }
        }
        unset($item);
        return $value;
    }
}
