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

namespace pocketmine\world\map;

use pocketmine\item\FilledMap;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function count;
use function intdiv;

final class MapManager{

	private const UPDATE_INTERVAL = 2;
	private const CHUNK_SAMPLES_PER_TICK = 16;
	private const CHUNKS_PER_SIDE = MapData::SIZE >> Chunk::COORD_BIT_SIZE;

	/** @var \WeakMap<Server, self>|null */
	private static ?\WeakMap $instances = null;

	/** @var \WeakMap<Player, array<int, array{int, ?array{int, int, int, int}}>> */
	private \WeakMap $viewers;
	/** @var \WeakMap<MapData, array{int, int}> Next chunk index and earliest scan tick. */
	private \WeakMap $scans;

	private int $sampleTick = -1;
	private int $sampleBudget = 0;

	private function __construct(private MapStore $store){
		$this->viewers = new \WeakMap();
		$this->scans = new \WeakMap();
	}

	private static function get(Server $server) : self{
		$instances = self::$instances ??= new \WeakMap();
		return $instances[$server] ??= new self(new MapStore($server->getDataPath() . "maps"));
	}

	public static function createFor(Player $player, bool $locator) : ?FilledMap{
		$position = $player->getPosition();
		$world = $position->getWorld();
		try{
			$manager = self::get($player->getServer());
			$map = $manager->store->create(
				$world->getFolderName(),
				$world->getDimension(),
				$position->getFloorX(),
				$position->getFloorZ(),
				$locator
			);
			$index = $manager->store->nextNameIndex();
		}catch(\RuntimeException $e){
			$player->getServer()->getLogger()->error("Could not create map data: " . $e->getMessage());
			return null;
		}

		$item = VanillaItems::FILLED_MAP();
		$item->setMap($map->id, $locator, $index);
		// The first MapInfoRequest may arrive before the first held-item update.
		$manager->sample($player, $map, $player->getServer()->getTick(), true);
		return $item;
	}

	public static function saveWorld(World $world) : void{
		$server = $world->getServer();
		$manager = self::$instances[$server] ?? null;
		try{
			$manager?->store->saveWorld($world->getFolderName());
		}catch(\RuntimeException $e){
			$server->getLogger()->error("Could not save map data: " . $e->getMessage());
		}
	}

	/** @param iterable<Item> $items */
	private static function hasMap(iterable $items, int $id) : bool{
		foreach($items as $item){
			if($item instanceof FilledMap && !$item->isNull() && $item->getMapId() === $id){
				return true;
			}
		}
		return false;
	}

	public static function request(Player $player, int $id) : void{
		if($id <= 0 || (!self::hasMap($player->getOffHandInventory()->getContents(), $id) && !self::hasMap($player->getInventory()->getContents(), $id))){
			return;
		}
		$manager = self::get($player->getServer());
		$map = $manager->findMap($player, $id);
		if($map !== null){
			$player->getNetworkSession()->sendDataPacket($map->createPacket(null, self::marker($player, $map), $player->getId()));
		}
	}

	public static function tickPlayer(Player $player, int $tick) : void{
		if(($tick + $player->getId()) % self::UPDATE_INTERVAL !== 0 || $player->getNetworkSession()->isAwaitingDimensionChangeAck()){
			return;
		}

		$ids = [];
		foreach([$player->getInventory()->getItemInHand(), $player->getOffHandInventory()->getItemInHand()] as $item){
			if($item instanceof FilledMap && ($id = $item->getMapId()) !== null){
				$ids[$id] = $id;
			}
		}
		$server = $player->getServer();
		if($ids === []){
			$manager = self::$instances[$server] ?? null;
			if($manager !== null){
				unset($manager->viewers[$player]);
			}
			return;
		}

		$manager = self::get($server);
		$previous = $manager->viewers[$player] ?? [];
		$current = [];
		foreach($ids as $id){
			$map = $manager->findMap($player, $id);
			if($map === null){
				continue;
			}
			[$revision, $oldMarker] = $previous[$id] ?? [null, null];
			$manager->sample($player, $map, $tick, $revision === null);
			$marker = self::marker($player, $map);
			if($revision !== $map->getRevision() || $oldMarker !== $marker){
				if(!$player->getNetworkSession()->sendDataPacket($map->createPacket($revision, $marker, $player->getId()))){
					if($revision !== null){
						$current[$id] = [$revision, $oldMarker];
					}
					continue;
				}
			}
			$current[$id] = [$map->getRevision(), $marker];
		}
		$manager->viewers[$player] = $current;
	}

	private function findMap(Player $player, int $id) : ?MapData{
		try{
			return $this->store->get($id);
		}catch(\RuntimeException $e){
			$player->getServer()->getLogger()->error("Could not read map data: " . $e->getMessage());
			return null;
		}
	}

	private static function isInMapWorld(World $world, MapData $map) : bool{
		return $world->getFolderName() === $map->world && $world->getDimension() === $map->dimension;
	}

	/** @return array{int, int, int, int}|null */
	private static function marker(Player $player, MapData $map) : ?array{
		$location = $player->getLocation();
		return self::isInMapWorld($location->getWorld(), $map) ? $map->marker($location->x, $location->z, $location->yaw) : null;
	}

	private function sample(Player $player, MapData $map, int $tick, bool $firstUpdate) : void{
		$position = $player->getPosition();
		$world = $position->getWorld();
		if(!self::isInMapWorld($world, $map) || $player->isSpectator()){
			return;
		}
		if($this->sampleTick !== $tick){
			$this->sampleTick = $tick;
			$this->sampleBudget = self::CHUNK_SAMPLES_PER_TICK;
		}
		if($this->sampleBudget === 0){
			return;
		}

		// Scan the whole level-zero map, one loaded chunk per update. Sampling
		// only the nearest nine chunks left most of the paper permanently blank.
		$side = self::CHUNKS_PER_SIDE;
		[$i, $nextTick] = $this->scans[$map] ?? [0, 0];
		if(!$firstUpdate){
			if($tick < $nextTick){
				return;
			}
			// Spread busy servers over multiple rounds. Only advance a map's
			// cursor when it gets a turn, so skipped ticks cannot leave holes.
			$rounds = 1 + intdiv(count($this->viewers), self::CHUNK_SAMPLES_PER_TICK);
			$this->scans[$map] = [($i + 1) % ($side * $side), $tick + self::UPDATE_INTERVAL * $rounds];
		}
		$x = $firstUpdate ? $position->getFloorX() >> Chunk::COORD_BIT_SIZE :
			($map->centerX >> Chunk::COORD_BIT_SIZE) - intdiv($side, 2) + $i % $side;
		$z = $firstUpdate ? $position->getFloorZ() >> Chunk::COORD_BIT_SIZE :
			($map->centerZ >> Chunk::COORD_BIT_SIZE) - intdiv($side, 2) + intdiv($i, $side);
		$dx = ($x << Chunk::COORD_BIT_SIZE) + 8 - $position->x;
		$dz = ($z << Chunk::COORD_BIT_SIZE) + 8 - $position->z;
		if($dx * $dx + $dz * $dz > MapData::SIZE ** 2){
			return;
		}
		if($map->coversChunk($x, $z) && ($chunk = $world->getChunk($x, $z)) !== null && $chunk->isPopulated()){
			--$this->sampleBudget;
			$map->sampleChunk($chunk, $x, $z);
		}
	}
}
