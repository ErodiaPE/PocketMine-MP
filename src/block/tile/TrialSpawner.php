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

namespace pocketmine\block\tile;

use pocketmine\block\utils\TrialSpawnerRun;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use function floor;
use function is_finite;
use function min;
use function preg_match;
use function strlen;

final class TrialSpawner extends PreservedDataTile{
	private const TAG_NORMAL_CONFIG = "normal_config";
	private const TAG_OMINOUS_CONFIG = "ominous_config";
	private const TAG_SPAWN_DATA = "spawn_data";
	private const TAG_ENTITY_ID = "TypeId";
	private const TAG_ENTITY_ID_ALTERNATE = "TypeID";
	private const TAG_REWARDS = "PMMP_Rewards";
	private const TAG_RUN_DATA = "PMMP_TrialRun";
	private const MAX_MOBS = 128;

	/** @var array<int, Living> */
	private array $activeMobs = [];
	private int $nextUpdateTick = 0;

	/** @return array<int, Living> */
	public function getActiveMobs() : array{
		return $this->activeMobs;
	}

	public function addActiveMob(Living $mob) : void{
		$mob->setCanSaveWithChunk(false);
		$this->activeMobs[$mob->getId()] = $mob;
	}

	public function removeActiveMob(int $id) : bool{
		if(!isset($this->activeMobs[$id])){
			return false;
		}
		unset($this->activeMobs[$id]);
		return true;
	}

	public function close() : void{
		foreach($this->activeMobs as $mob){
			if(!$mob->isClosed() && $mob->isAlive()){
				$mob->flagForDespawn();
			}
		}
		$this->activeMobs = [];
		parent::close();
	}

	public function getNextUpdateTick() : int{
		return $this->nextUpdateTick;
	}

	public function setNextUpdateTick(int $tick) : void{
		if($tick < 0){
			throw new \InvalidArgumentException("The update tick must be non-negative");
		}
		$this->nextUpdateTick = $tick;
	}

	public function getEntityTypeId() : ?string{
		$spawnData = $this->getStoredCompound(self::TAG_SPAWN_DATA);
		$id = self::readStringTag($spawnData?->getTag(self::TAG_ENTITY_ID))
			?? self::readStringTag($spawnData?->getTag(self::TAG_ENTITY_ID_ALTERNATE));
		return $id !== null && self::isValidEntityId($id) ? $id : null;
	}

	public function setEntityTypeId(?string $id) : void{
		if($id !== null && !self::isValidEntityId($id)){
			throw new \InvalidArgumentException("Expected a namespaced entity ID");
		}
		$spawnData = $this->getStoredCompound(self::TAG_SPAWN_DATA) ?? new CompoundTag();
		if($id !== null){
			if($spawnData->getTag(self::TAG_ENTITY_ID_ALTERNATE) !== null){
				$spawnData->setString(self::TAG_ENTITY_ID_ALTERNATE, $id);
			}
			$spawnData->setString(self::TAG_ENTITY_ID, $id);
		}else{
			$spawnData->removeTag(self::TAG_ENTITY_ID, self::TAG_ENTITY_ID_ALTERNATE);
		}
		$this->setStoredTag(self::TAG_SPAWN_DATA, $spawnData->getCount() > 0 ? $spawnData : null);
	}

	private static function isValidEntityId(string $id) : bool{
		return strlen($id) <= 255 && preg_match('/^[a-z0-9._-]+:[a-z0-9._\/-]+$/D', $id) === 1;
	}

	public function getRequiredPlayerRange() : int{
		$range = $this->getStoredInteger("required_player_range") ?? $this->getStoredInteger("RequiredPlayerRange");
		return $range !== null && $range >= 1 && $range <= 128 ? $range : 14;
	}

	private function getConfigNumber(string $field, bool $ominous, float $default) : float{
		foreach($ominous ? [self::TAG_OMINOUS_CONFIG, self::TAG_NORMAL_CONFIG] : [self::TAG_NORMAL_CONFIG] as $name){
			$tag = $this->getStoredCompound($name)?->getTag($field);
			$value = $tag instanceof FloatTag || $tag instanceof DoubleTag ? $tag->getValue() : self::readIntegerTag($tag);
			if($value !== null && is_finite($value) && $value >= 0){
				return $value;
			}
		}
		return $default;
	}

	public function getSpawnRange(bool $ominous = false) : int{
		$range = $this->getConfigNumber("spawn_range", $ominous, 4);
		return $range >= 1 && $range <= 128 ? (int) $range : 4;
	}

	public function getSpawnInterval(bool $ominous = false) : int{
		$interval = $this->getConfigNumber("ticks_between_spawn", $ominous, 40);
		return $interval >= 1 && $interval <= 0x7fffffff ? (int) $interval : 40;
	}

	public function getEntityLimit(bool $ominous, int $players) : int{
		return $this->getScaledEntityLimit("total_mobs", "total_mobs_added_per_player", $ominous, $players, 6, 2);
	}

	public function getSimultaneousEntityLimit(bool $ominous, int $players) : int{
		return $this->getScaledEntityLimit("simultaneous_mobs", "simultaneous_mobs_added_per_player", $ominous, $players, 2, 1);
	}

	private function getScaledEntityLimit(string $base, string $perPlayer, bool $ominous, int $players, int $defaultBase, int $defaultPerPlayer) : int{
		if($players < 1){
			return 0;
		}
		$limit = $this->getConfigNumber($base, $ominous, $defaultBase);
		if($players > 1){
			$limit += $this->getConfigNumber($perPlayer, $ominous, $defaultPerPlayer) * ($players - 1);
		}
		return (int) min(self::MAX_MOBS, floor($limit));
	}

	/** @return list<Item> */
	public function getRewards() : array{
		return self::readItemList($this->getStoredTag(self::TAG_REWARDS)) ?? [];
	}

	/** @param list<Item> $items */
	public function setRewards(array $items) : void{
		$this->setStoredTag(self::TAG_REWARDS, $items !== [] ? self::writeItemList($items) : null);
	}

	public function getRunData() : ?TrialSpawnerRun{
		$tag = $this->getStoredCompound(self::TAG_RUN_DATA);
		return $tag !== null ? TrialSpawnerRun::fromNbt($tag) : null;
	}

	public function setRunData(?TrialSpawnerRun $run) : void{
		$this->setStoredTag(self::TAG_RUN_DATA, $run?->toNbt());
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$id = $this->getEntityTypeId();
		if($id !== null){
			$nbt->setTag(self::TAG_SPAWN_DATA, CompoundTag::create()
				->setString(self::TAG_ENTITY_ID, $id)
				->setInt("Weight", 1));
		}
	}
}
