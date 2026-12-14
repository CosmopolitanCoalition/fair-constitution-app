<?php

namespace App\Services\Node\BundleCheck;

use App\Services\Node\BundlePrograms;

/**
 * Lane bundle-check (W-0747). What the box reports, in the shape InstallCheck reads.
 *
 *   ports_in_use  the host ports of the node itself and of every program the host reports running
 *   present       the services that are always there, and the programs and services running now
 *   dependents    who uses each catalogue program
 *   verified      declaration fingerprints the host step reported as checked (none yet)
 *
 * It reads the last host report of each catalogue program (a handful of indexed rows). It asks no
 * program and fetches nothing.
 */
class BoxFacts
{
    public function __construct(private readonly BundlePrograms $programs) {}

    /**
     * @param  string|null  $exceptProgram  a program whose own ports do not count, because the check is about it
     * @return array{ports_in_use: list<int>, present: list<string>, dependents: array<string, list<string>>, verified: list<string>}
     */
    public function read(?string $exceptProgram = null): array
    {
        $ports = array_map('intval', (array) config('bundle_check.core_ports', []));
        $present = array_map('strval', (array) config('bundle_check.core_services', []));
        foreach (BundlePrograms::PROGRAMS as $id => $program) {
            if ($this->programs->health($id)['state'] !== 'running') {
                continue;
            }
            $present[] = $id;
            foreach ($program['services'] as $service) {
                $present[] = (string) $service;
            }
            if ($id === $exceptProgram) {
                continue;
            }
            foreach ((array) (BundleDeclarations::PROGRAMS[$id]['ports'] ?? []) as $port) {
                $parsed = InstallCheck::parsePort($port);
                if ($parsed !== null && $parsed['host_port'] !== null) {
                    $ports[] = $parsed['host_port'];
                }
            }
        }

        return [
            'ports_in_use' => array_values(array_unique($ports)),
            'present' => array_values(array_unique($present)),
            'dependents' => BundleDeclarations::dependents(),
            'verified' => [],
        ];
    }
}
