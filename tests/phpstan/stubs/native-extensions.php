<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

//Signatures of the optional extensions, so that analysis works without installing them.

/**
 * @param pocketmine\network\mcpe\NetworkSession[] $sessions
 * @param list<string>                             $packets
 */
function packetbatch_broadcast(array $sessions, array $packets) : bool{}

final class PacketBatchEncryptor{
	public function __construct(string $key, string $iv){}
	public function encrypt(string $payload) : string{}
}

/**
 * @param array<int, list<string>>              $batches
 * @param array<int, PacketBatchEncryptor|null> $encryptors
 * @return array<int, string>
 */
function packetbatch_encode(array $batches, array $encryptors, int $level, ?int $threshold) : array{}

/**
 * @param array<int, int>  $lightFilters
 * @param array<int, int>  $lightEmitters
 * @param array<int, true> $directSkyLightBlockers
 * @return array{string, string, string}|null
 */
function chunklight_calculate(string $terrain, int $minSubChunk, int $maxSubChunk, array $lightFilters, array $lightEmitters, array $directSkyLightBlockers) : ?array{}

/**
 * @param array<int, array{int, int, int, int}>                                  $nodes
 * @param array<int, int>                                                        $lightFilters
 * @param callable(int, int, int) : (array{string, int, string, list<int>}|null) $sectionLoader
 * @return array{int, list<array{int, int, int, string}>}
 */
function chunklight_propagate(array $nodes, array $lightFilters, callable $sectionLoader) : array{}

/**
 * @param int[] $permutations
 * @return float[][][]
 */
function fastnoise_simplex3d(array $permutations, float $offsetX, float $offsetY, float $offsetZ, int $octaves, float $persistence, float $expansion, int $xSize, int $ySize, int $zSize, int $xSamplingRate, int $ySamplingRate, int $zSamplingRate, int $x, int $y, int $z) : array{}
