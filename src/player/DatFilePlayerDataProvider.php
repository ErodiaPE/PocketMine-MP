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

namespace pocketmine\player;

use pocketmine\errorhandler\ErrorToExceptionHandler;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\scheduler\AsyncPool;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function file_exists;
use function function_exists;
use function nbt_read;
use function nbt_write;
use function rename;
use function strtolower;
use function zlib_decode;
use function zlib_encode;
use const NBT_FORMAT_BIG_ENDIAN;
use const ZLIB_ENCODING_GZIP;

/**
 * Stores player data in a single .dat file per player. Each file is gzipped big-endian NBT.
 */
final class DatFilePlayerDataProvider implements PlayerDataProvider{

	/**
	 * @var array[] lowercase name => encoded data and the task writing them
	 * @phpstan-var array<string, array{string, PlayerDataSaveTask}>
	 */
	private array $pendingWrites = [];

	/**
	 * @param AsyncPool|null $asyncPool    If given, files are written in the background
	 * @param \Closure|null  $onAsyncError Called with the player name and error message if a background write failed
	 * @phpstan-param (\Closure(string $name, string $error) : void)|null $onAsyncError
	 */
	public function __construct(
		private string $path,
		private ?AsyncPool $asyncPool = null,
		private ?\Closure $onAsyncError = null
	){}

	private function getPlayerDataPath(string $username) : string{
		return Path::join($this->path, strtolower($username) . '.dat');
	}

	private function handleCorruptedPlayerData(string $name) : void{
		$path = $this->getPlayerDataPath($name);
		rename($path, $path . '.bak');
	}

	public function hasData(string $name) : bool{
		return isset($this->pendingWrites[strtolower($name)]) || file_exists($this->getPlayerDataPath($name));
	}

	public function loadData(string $name) : ?CompoundTag{
		$name = strtolower($name);
		if(isset($this->pendingWrites[$name])){
			return $this->decode($this->pendingWrites[$name][0]);
		}
		$path = $this->getPlayerDataPath($name);

		if(!file_exists($path)){
			return null;
		}

		try{
			$contents = Filesystem::fileGetContents($path);
		}catch(\RuntimeException $e){
			throw new PlayerDataLoadException("Failed to read player data file \"$path\": " . $e->getMessage(), 0, $e);
		}
		try{
			$decompressed = ErrorToExceptionHandler::trapAndRemoveFalse(fn() => zlib_decode($contents));
		}catch(\ErrorException $e){
			$this->handleCorruptedPlayerData($name);
			throw new PlayerDataLoadException("Failed to decompress raw player data for \"$name\": " . $e->getMessage(), 0, $e);
		}

		try{
			return $this->decode($decompressed);
		}catch(NbtDataException $e){ //corrupt data
			$this->handleCorruptedPlayerData($name);
			throw new PlayerDataLoadException("Failed to decode NBT data for \"$name\": " . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * @throws NbtDataException
	 */
	private function decode(string $encoded) : CompoundTag{
		return (function_exists('nbt_read') ?
			nbt_read($encoded, NBT_FORMAT_BIG_ENDIAN) :
			(new BigEndianNbtSerializer())->read($encoded)
		)->mustGetCompoundTag();
	}

	public function saveData(string $name, CompoundTag $data) : void{
		$root = new TreeRoot($data);
		$encoded = function_exists('nbt_write') ?
			nbt_write($root, NBT_FORMAT_BIG_ENDIAN) :
			(new BigEndianNbtSerializer())->write($root);
		if($this->asyncPool === null){
			$this->write($name, $encoded);
			return;
		}

		$name = strtolower($name);
		if(isset($this->pendingWrites[$name])){
			$this->pendingWrites[$name][1]->cancel(); //tasks may run in any order, this one must not overwrite newer data
		}
		$task = new PlayerDataSaveTask($this->getPlayerDataPath($name), $encoded, function(PlayerDataSaveTask $task, ?string $error) use ($name) : void{
			if(($this->pendingWrites[$name][1] ?? null) === $task){
				unset($this->pendingWrites[$name]);
				if($error !== null && $this->onAsyncError !== null){
					($this->onAsyncError)($name, $error);
				}
			}
		});
		$this->pendingWrites[$name] = [$encoded, $task];
		$this->asyncPool->submitTask($task);
	}

	/**
	 * Writes everything which wasn't written yet, and makes all future saves write the files directly.
	 * This doesn't need the async workers to be working.
	 * @internal
	 */
	public function stopAsyncWrites() : void{
		$this->asyncPool = null;
		foreach(Utils::promoteKeys($this->pendingWrites) as $name => [$encoded, $task]){
			if(!$task->cancel()){
				try{
					$this->write((string) $name, $encoded);
				}catch(PlayerDataSaveException $e){
					if($this->onAsyncError !== null){
						($this->onAsyncError)((string) $name, $e->getMessage());
					}
				}
			}
		}
		$this->pendingWrites = [];
	}

	/**
	 * @throws PlayerDataSaveException
	 */
	private function write(string $name, string $encoded) : void{
		$contents = Utils::assumeNotFalse(zlib_encode($encoded, ZLIB_ENCODING_GZIP), "zlib_encode() failed unexpectedly");
		try{
			Filesystem::safeFilePutContents($this->getPlayerDataPath($name), $contents);
		}catch(\RuntimeException $e){
			throw new PlayerDataSaveException("Failed to write player data file: " . $e->getMessage(), 0, $e);
		}
	}
}
