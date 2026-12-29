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

use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\TreeRoot;
use pocketmine\utils\Filesystem;
use pocketmine\world\Dimension;
use function array_key_first;
use function count;
use function file_exists;
use function file_get_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function random_int;

final class MapStore{

	private const MAX_CACHE_SIZE = 64;
	private const MAX_FILE_BYTES = 128 * 1024;
	private const MAX_ID = (1 << 53) - 1;

	/** @var array<int, MapData> */
	private array $cache = [];

	public function __construct(private string $directory){}

	/** Bedrock numbers newly opened maps independently of their unique storage ID. */
	public function nextNameIndex() : int{
		$path = $this->directory . "/last_map_index";
		$index = is_file($path) ? (int) Filesystem::fileGetContents($path) : 0;
		$next = $index >= 0 && $index < 0x7fffffff ? $index + 1 : 1;
		Filesystem::safeFilePutContents($path, (string) $next);
		return $next;
	}

	public function create(string $world, Dimension $dimension, int $x, int $z, bool $locator) : MapData{
		if(!is_dir($this->directory) && !@mkdir($this->directory) && !is_dir($this->directory)){
			throw new \RuntimeException("Could not create the map data directory");
		}
		do{
			$id = random_int(1, self::MAX_ID);
		}while(file_exists($this->path($id)));

		$this->makeCacheSpace();
		$map = MapData::create($id, $world, $dimension, $x, $z, $locator);
		// Reserve the ID and store the blank map before it can enter an inventory.
		$this->write($map);
		return $this->cache[$id] = $map;
	}

	public function get(int $id) : ?MapData{
		if($id <= 0 || $id > self::MAX_ID){
			return null;
		}
		$cached = $this->cache[$id] ?? null;
		if($cached !== null){
			unset($this->cache[$id]);
			return $this->cache[$id] = $cached;
		}

		$path = $this->path($id);
		if(!is_file($path) || ($bytes = @file_get_contents($path, length: self::MAX_FILE_BYTES)) === false){
			return null;
		}
		try{
			$offset = 0;
			$tag = (new BigEndianNbtSerializer())->read($bytes, $offset, 2)->mustGetCompoundTag();
			$map = MapData::fromNbt($tag);
		}catch(NbtException | \InvalidArgumentException | \ValueError){
			return null;
		}
		if($map->id !== $id){
			return null;
		}
		$this->makeCacheSpace();
		return $this->cache[$id] = $map;
	}

	public function saveWorld(string $world) : void{
		foreach($this->cache as $map){
			if($map->world === $world && $map->isDirty()){
				$this->write($map);
			}
		}
	}

	private function path(int $id) : string{
		return $this->directory . "/" . $id . ".nbt";
	}

	private function makeCacheSpace() : void{
		if(count($this->cache) >= self::MAX_CACHE_SIZE){
			$oldest = array_key_first($this->cache);
			$map = $this->cache[$oldest];
			if($map->isDirty()){
				$this->write($map);
			}
			unset($this->cache[$oldest]);
		}
	}

	private function write(MapData $map) : void{
		Filesystem::safeFilePutContents($this->path($map->id), (new BigEndianNbtSerializer())->write(new TreeRoot($map->toNbt())));
		$map->markSaved();
	}
}
