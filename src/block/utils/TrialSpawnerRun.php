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

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use Ramsey\Uuid\Uuid;
use function array_keys;
use function array_map;
use function count;
use function strtolower;

/**
 * The durable progress of one trial. Live mobs are tracked by the tile while its chunk is loaded.
 * @internal
 */
final class TrialSpawnerRun{
	public const MAX_PLAYERS = 128;

	/** @param list<string> $players */
	public function __construct(
		public readonly array $players,
		public readonly int $defeated = 0,
		public readonly int $rewardIndex = 0,
		public readonly int $cooldownUntil = 0
	){}

	public function toNbt() : CompoundTag{
		return CompoundTag::create()
			->setTag("Players", new ListTag(array_map(static fn(string $id) => new StringTag($id), $this->players)))
			->setInt("Defeated", $this->defeated)
			->setInt("RewardIndex", $this->rewardIndex)
			->setLong("CooldownUntil", $this->cooldownUntil);
	}

	public static function fromNbt(CompoundTag $nbt) : ?self{
		$playersTag = $nbt->getTag("Players");
		$players = $playersTag instanceof ListTag ? $playersTag->cast(StringTag::class) : null;
		$defeated = $nbt->getTag("Defeated");
		$rewardIndex = $nbt->getTag("RewardIndex");
		$cooldownUntil = $nbt->getTag("CooldownUntil");
		if(
			$players === null || count($players) === 0 || count($players) > self::MAX_PLAYERS ||
			!$defeated instanceof IntTag || $defeated->getValue() < 0 || $defeated->getValue() > 128 ||
			!$rewardIndex instanceof IntTag || $rewardIndex->getValue() < 0 ||
			!$cooldownUntil instanceof LongTag || $cooldownUntil->getValue() < 0
		){
			return null;
		}
		$ids = [];
		foreach($players as $playerTag){
			$id = $playerTag->getValue();
			if(!Uuid::isValid($id)){
				return null;
			}
			$ids[strtolower($id)] = true;
		}
		return new self(array_keys($ids), $defeated->getValue(), $rewardIndex->getValue(), $cooldownUntil->getValue());
	}
}
