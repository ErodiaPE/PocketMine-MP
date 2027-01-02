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

final class PacketBatchDecryptor{
	public function __construct(string $key, string $iv){}
	public function decrypt(string $payload) : string{}
}

/**
 * @param array<int, list<string>>              $batches
 * @param array<int, PacketBatchEncryptor|null> $encryptors
 * @return array<int, string>
 */
function packetbatch_encode(array $batches, array $encryptors, int $level, ?int $threshold) : array{}

/**
 * @return list<string>
 */
function packetbatch_decode(string $payload, ?PacketBatchDecryptor $decryptor, bool $enableCompression, int $expectedCompressionType, int $maxDecompressionSize, int $maxPackets) : array{}

const NBT_FORMAT_LITTLE_ENDIAN = 0;
const NBT_FORMAT_NETWORK = 1;
const NBT_FORMAT_BIG_ENDIAN = 2;

function nbt_read(string $buffer, int $format = 0, int &$offset = 0, int $maxDepth = 0) : pocketmine\nbt\TreeRoot{}

/**
 * @return list<pocketmine\nbt\TreeRoot>
 */
function nbt_read_multiple(string $buffer, int $format = 0, int $maxDepth = 0) : array{}

function nbt_read_headless(string $buffer, int $format, int $rootType, int &$offset = 0, int $maxDepth = 0) : pocketmine\nbt\tag\Tag{}

function nbt_write(pocketmine\nbt\TreeRoot $root, int $format = 0) : string{}

/**
 * @param pocketmine\nbt\TreeRoot[] $roots
 */
function nbt_write_multiple(array $roots, int $format = 0) : string{}

function nbt_write_headless(pocketmine\nbt\tag\Tag $tag, int $format = 0) : string{}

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

function erodia_worldgen_chunk(string $dimension, int $seed, bool $structures, int $x, int $z) : string{}

/**
 * @param float[][][] $noise
 * @param list<float> $minima
 * @param list<float> $maxima
 * @return array<int, array{int, string, non-empty-list<int>}>
 */
function fastnoise_normal_terrain(array $noise, array $minima, array $maxima, int $lower, int $upper, int $waterY, int $air, int $bedrock, int $stone, int $water) : array{}

/**
 * @param array<int, int>    $blocks
 * @param array<int, string> $biomes
 * @return non-empty-list<string>|null
 */
function erodia_chunk_blobs_v1(string $terrain, int $minY, int $maxY, array $blocks, array $biomes) : ?array{}

/**
 * @param array<int, float>                                                                                           $blastResistance
 * @param callable(int, int, int) : (array{0: int, 1: string, 2: list<int>, 3?: int, 4?: string, 5?: list<int>}|null) $sectionLoader
 * @return list<int>
 */
function blast_rays(float $x, float $y, float $z, float $radius, int $minY, int $maxY, int $air, bool $includeAir, array $blastResistance, callable $sectionLoader) : array{}

/**
 * @param list<float>                                                                                                 $boxes
 * @param array<int, int>                                                                                             $collisionInfo
 * @param callable(int, int, int) : (array{0: int, 1: string, 2: list<int>, 3?: int, 4?: string, 5?: list<int>}|null) $sectionLoader
 * @param callable(int, int, int) : list<array{float, float, float, float, float, float}>                             $shapeLoader
 * @return list<float>
 */
function blast_exposure(float $x, float $y, float $z, int $minY, int $maxY, array $boxes, array $collisionInfo, callable $sectionLoader, callable $shapeLoader) : array{}
