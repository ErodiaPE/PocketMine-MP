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

use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\WorldData;
use function is_array;
use function is_int;
use function json_decode;
use function mt_rand;
use const JSON_THROW_ON_ERROR;

/** @internal Independent rain and thunder timers, in game ticks. */
final class Weather{
	/** @var array<int, bool>|null */
	private static ?array $rainBiomes = null;

	public function __construct(
		private bool $rain,
		private bool $thunder,
		private int $rainTime,
		private int $thunderTime
	){}

	public static function load(WorldData $data) : self{
		return new self($data->getRainLevel() > 0, $data->getLightningLevel() > 0, $data->getRainTime(), $data->getLightningTime());
	}

	public function save(WorldData $data) : void{
		$data->setRainLevel($this->rain ? 1 : 0);
		$data->setLightningLevel($this->thunder ? 1 : 0);
		$data->setRainTime($this->rainTime);
		$data->setLightningTime($this->thunderTime);
	}

	public function isRaining() : bool{ return $this->rain; }

	public function isThundering() : bool{ return $this->rain && $this->thunder; }

	/** Returns whether the visible weather changed. A new world's zero timers start a clear interval. */
	public function tick() : bool{
		$changed = false;
		if($this->rainTime > 0 && --$this->rainTime === 0){
			$this->rain = !$this->rain;
			$changed = true;
		}
		if($this->thunderTime > 0 && --$this->thunderTime === 0){
			$this->thunder = !$this->thunder;
			$changed = $changed || $this->rain;
		}
		if($this->rainTime <= 0){
			$this->rainTime = $this->rain ? mt_rand(12000, 24000) : mt_rand(12000, 180000);
		}
		if($this->thunderTime <= 0){
			$this->thunderTime = $this->thunder ? mt_rand(3600, 15600) : mt_rand(12000, 180000);
		}
		return $changed;
	}

	/** Snow and dry biomes do not count as water contact. */
	public static function canRainInBiome(int $id) : bool{
		if(self::$rainBiomes === null){
			$definitions = json_decode(Filesystem::fileGetContents(BedrockDataFiles::BIOME_DEFINITIONS_JSON), true, flags: JSON_THROW_ON_ERROR);
			$ids = json_decode(Filesystem::fileGetContents(BedrockDataFiles::BIOME_ID_MAP_JSON), true, flags: JSON_THROW_ON_ERROR);
			if(!is_array($ids) || !is_array($definitions)){
				throw new \UnexpectedValueException("Invalid biome data");
			}
			self::$rainBiomes = [];
			foreach(Utils::promoteKeys($ids) as $name => $biomeId){
				$definition = $definitions["minecraft:" . $name] ?? null;
				if(is_int($biomeId) && is_array($definition)){
					self::$rainBiomes[$biomeId] = ($definition["rain"] ?? false) === true && ($definition["temperature"] ?? 0) >= 0.15;
				}
			}
		}
		return self::$rainBiomes[$id] ?? false;
	}
}
