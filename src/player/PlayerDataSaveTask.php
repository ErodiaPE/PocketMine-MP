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

use pocketmine\scheduler\AsyncTask;
use pocketmine\utils\Filesystem;
use function zlib_encode;
use const ZLIB_ENCODING_GZIP;

/**
 * Compresses player data and writes it to the disk in the background.
 * @internal
 */
final class PlayerDataSaveTask extends AsyncTask{
	private const TLS_KEY_ON_COMPLETION = "onCompletion";

	private bool $cancelled = false;
	private bool $written = false;

	/**
	 * @phpstan-param \Closure(PlayerDataSaveTask $task, ?string $error) : void $onCompletion
	 */
	public function __construct(
		private string $path,
		private string $data,
		\Closure $onCompletion
	){
		$this->storeLocal(self::TLS_KEY_ON_COMPLETION, $onCompletion);
	}

	public function onRun() : void{
		$contents = zlib_encode($this->data, ZLIB_ENCODING_GZIP);
		if($contents === false){
			$this->setResult("zlib_encode() failed unexpectedly");
			return;
		}
		$this->synchronized(function() use ($contents) : void{
			if($this->cancelled){
				return;
			}
			try{
				Filesystem::safeFilePutContents($this->path, $contents);
				$this->written = true;
			}catch(\RuntimeException $e){
				$this->setResult($e->getMessage());
			}
		});
	}

	/**
	 * Makes sure this task won't write anything after this returns. Waits if it's currently writing the file.
	 *
	 * @return bool whether the data were already written
	 */
	public function cancel() : bool{
		return $this->synchronized(function() : bool{
			$this->cancelled = true;
			return $this->written;
		});
	}

	public function onCompletion() : void{
		/** @phpstan-var \Closure(PlayerDataSaveTask, ?string) : void $onCompletion */
		$onCompletion = $this->fetchLocal(self::TLS_KEY_ON_COMPLETION);
		/** @var string|null $error */
		$error = $this->getResult();
		$onCompletion($this, $error);
	}
}
