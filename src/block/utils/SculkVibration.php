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

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\Carpet;
use pocketmine\block\SculkSensor;
use pocketmine\block\tile\SculkSensor as TileSculkSensor;
use pocketmine\block\tile\Tile;
use pocketmine\block\Wool;
use pocketmine\block\WoolSlab;
use pocketmine\block\WoolStairs;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\projectile\Projectile;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

final class SculkVibration{

	public function __construct(
		public readonly int $frequency,
		public readonly int $signalStrength,
		public readonly ?Player $causingPlayer
	){
		if($frequency < 1 || $frequency > 15 || $signalStrength < 1 || $signalStrength > 15){
			throw new \InvalidArgumentException("Invalid sculk vibration");
		}
	}

	/**
	 * Emits a vibration at a world position. The world is taken from the entity that caused it.
	 */
	public static function emit(Vector3 $origin, int $frequency, Entity $source, bool $suppressWhenSneaking = false) : void{
		if(
			($source instanceof Player && $source->isSpectator()) ||
			($suppressWhenSneaking && $source instanceof Living && $source->isSneaking())
		){
			return;
		}

		$world = $source->getWorld();
		$owner = $source instanceof Projectile ? $source->getOwningEntity() : $source;
		$player = $owner instanceof Player && !$owner->isSpectator() ? $owner : null;
		$checkForWoolUnderfoot = $frequency === 1;
		foreach(self::nearbyTiles($world, $origin, 16, TileSculkSensor::class) as $tile){
			if($checkForWoolUnderfoot){
				$checkForWoolUnderfoot = false;
				if(self::isWool($world->getBlock($origin->subtract(0, 0.01, 0)))){
					return;
				}
			}
			$sensor = $tile->getBlock();
			if($sensor instanceof SculkSensor){
				$sensor->receiveVibration($origin, $frequency, $player);
			}
		}
	}

	public static function isOccluded(World $world, Vector3 $from, Vector3 $to) : bool{
		if($from->floor()->equals($to->floor())){
			return false;
		}
		foreach(VoxelRayTrace::betweenPoints($from, $to) as $voxel){
			if(!$world->isInLoadedTerrain($voxel) || self::isWool($world->getBlock($voxel))){
				return true;
			}
		}
		return false;
	}

	private static function isWool(Block $block) : bool{
		return $block instanceof Wool || $block instanceof Carpet || $block instanceof WoolSlab || $block instanceof WoolStairs;
	}

	/**
	 * @template T of Tile
	 * @param class-string<T> $type
	 * @return \Generator<int, T, void, void>
	 */
	public static function nearbyTiles(World $world, Vector3 $origin, int $radius, string $type) : \Generator{
		$x = $origin->getFloorX();
		$z = $origin->getFloorZ();
		$maxChunkX = ($x + $radius) >> Chunk::COORD_BIT_SIZE;
		$maxChunkZ = ($z + $radius) >> Chunk::COORD_BIT_SIZE;
		for($chunkX = ($x - $radius) >> Chunk::COORD_BIT_SIZE; $chunkX <= $maxChunkX; ++$chunkX){
			for($chunkZ = ($z - $radius) >> Chunk::COORD_BIT_SIZE; $chunkZ <= $maxChunkZ; ++$chunkZ){
				foreach($world->getChunk($chunkX, $chunkZ)?->getSculkTiles() ?? [] as $tile){
					if($tile instanceof $type && !$tile->isClosed() && $tile->getPosition()->add(0.5, 0.5, 0.5)->distanceSquared($origin) <= $radius ** 2){
						yield $tile;
					}
				}
			}
		}
	}
}
