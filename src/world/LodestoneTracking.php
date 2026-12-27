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

namespace pocketmine\world;

use pocketmine\block\tile\Lodestone;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\PositionTrackingDBServerBroadcastPacket as Broadcast;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\Server;
use pocketmine\world\format\Chunk;
use Symfony\Component\Filesystem\Path;
use function json_decode;
use function json_encode;
use function sprintf;
use const JSON_THROW_ON_ERROR;

final class LodestoneTracking{
	private const LAST_HANDLE_KEY = "last_handle";
	private const MAX_HANDLE = 0x7fffffff;

	/** @var \WeakMap<Server, self>|null */
	private static ?\WeakMap $instances = null;

	private \LevelDB $database;

	public function __construct(string $path){
		$this->database = new \LevelDB($path);
	}

	public static function forServer(Server $server) : self{
		self::$instances ??= new \WeakMap();
		return self::$instances[$server] ??= new self(Path::join($server->getDataPath(), "lodestone-tracking"));
	}

	public function track(Lodestone $tile) : int{
		$position = $tile->getPosition();
		$world = $position->getWorld();
		$record = [
			$world->getFolderName(),
			$world->getDimension()->value,
			$position->getFloorX(),
			$position->getFloorY(),
			$position->getFloorZ()
		];
		$handle = $tile->getTrackingHandle();
		if($this->read($handle) === $record){
			return $handle;
		}

		$handle = (int) $this->database->get(self::LAST_HANDLE_KEY) + 1;
		if($handle > self::MAX_HANDLE){
			throw new \OverflowException("Lodestone tracking handles exhausted");
		}
		$batch = new \LevelDBWriteBatch();
		$batch->put(self::LAST_HANDLE_KEY, (string) $handle);
		$batch->put((string) $handle, json_encode($record, JSON_THROW_ON_ERROR));
		$this->database->write($batch, ["sync" => true]);
		$tile->setTrackingHandle($handle);
		return $handle;
	}

	public function destroy(Lodestone $tile) : void{
		$handle = $tile->getTrackingHandle();
		$record = $this->read($handle);
		if($record === null){
			return;
		}
		$position = $tile->getPosition();
		$world = $position->getWorld();
		if($record !== [$world->getFolderName(), $world->getDimension()->value, $position->getFloorX(), $position->getFloorY(), $position->getFloorZ()]){
			return;
		}

		$this->database->delete((string) $handle, ["sync" => true]);
		$packet = self::packet(Broadcast::ACTION_DESTROY, $handle, $record);
		foreach($world->getServer()->getOnlinePlayers() as $player){
			if(self::hasCompass($player, $handle)){
				$player->getNetworkSession()->sendDataPacket($packet);
			}
		}
	}

	public static function hasCompass(\pocketmine\player\Player $player, int $handle) : bool{
		if($handle > 0){
			foreach([$player->getInventory(), $player->getOffHandInventory()] as $inventory){
				foreach($inventory->getContents() as $item){
					if($item instanceof \pocketmine\item\LodestoneCompass && $item->getTrackingHandle() === $handle){
						return true;
					}
				}
			}
		}
		return false;
	}

	public function query(World $world, int $handle) : Broadcast{
		$record = $this->read($handle);
		if($record === null){
			return self::packet(Broadcast::ACTION_NOT_FOUND, $handle);
		}
		[$folder, $dimension, $x, $y, $z] = $record;
		if($folder !== $world->getFolderName()){
			// A genuine dimension mismatch is handled by the client using the record's dimension.
			return $dimension !== $world->getDimension()->value ?
				self::packet(Broadcast::ACTION_UPDATE, $handle, $record) :
				self::packet(Broadcast::ACTION_NOT_FOUND, $handle);
		}
		if($dimension !== $world->getDimension()->value){
			return self::packet(Broadcast::ACTION_NOT_FOUND, $handle);
		}
		// Network queries must not cause synchronous chunk loads.
		if($world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)){
			$tile = $world->getTileAt($x, $y, $z);
			if(!$tile instanceof Lodestone || $tile->getTrackingHandle() !== $handle){
				return self::packet(Broadcast::ACTION_DESTROY, $handle, $record);
			}
		}
		return self::packet(Broadcast::ACTION_UPDATE, $handle, $record);
	}

	/** @return array{string, int, int, int, int}|null */
	private function read(int $handle) : ?array{
		if($handle <= 0 || $handle > self::MAX_HANDLE){
			return null;
		}
		$data = $this->database->get((string) $handle);
		if($data === false){
			return null;
		}
		/** @var array{string, int, int, int, int} */
		return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
	}

	/** @param array{string, int, int, int, int}|null $record */
	private static function packet(int $action, int $handle, ?array $record = null) : Broadcast{
		$nbt = CompoundTag::create()
			->setByte("version", 1)
			->setString("id", sprintf("0x%08X", $handle & 0xffffffff))
			->setByte("status", $action === Broadcast::ACTION_UPDATE ? 0 : 2);
		if($record !== null){
			[, $dimension, $x, $y, $z] = $record;
			$nbt->setInt("dim", $dimension)
				->setTag("pos", new ListTag([new IntTag($x), new IntTag($y), new IntTag($z)]));
		}
		return Broadcast::create($action, $handle, new CacheableNbt($nbt));
	}
}
