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

use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use Ramsey\Uuid\Uuid;
use function is_finite;
use function max;
use function strtolower;

final class Vault extends PreservedDataTile{
	private const TAG_CONFIG = "config";
	private const TAG_DATA = "data";
	private const TAG_KEY = "key_item";
	private const TAG_DISPLAY_ITEM = "display_item";
	private const TAG_PENDING_REWARDS = "items_to_eject";
	private const TAG_REWARDS = "PMMP_Rewards";
	private const TAG_REWARDED_PLAYERS = "PMMP_RewardedPlayers";
	private int $nextUpdateTick = 0;

	public function getNextUpdateTick() : int{
		return $this->nextUpdateTick;
	}

	public function setNextUpdateTick(int $tick) : void{
		if($tick < 0){
			throw new \InvalidArgumentException("The update tick must be non-negative");
		}
		$this->nextUpdateTick = $tick;
	}

	public function getActivationRange() : float{
		return $this->getConfiguredRange("activation_range", 4.0);
	}

	public function getDeactivationRange() : float{
		return max($this->getActivationRange(), $this->getConfiguredRange("deactivation_range", 4.5));
	}

	private function getConfiguredRange(string $field, float $default) : float{
		$tag = $this->getStoredCompound(self::TAG_CONFIG)?->getTag($field);
		$range = $tag instanceof FloatTag || $tag instanceof DoubleTag ? $tag->getValue() : self::readIntegerTag($tag);
		return $range !== null && is_finite($range) && $range > 0 && $range <= 128 ? $range : $default;
	}

	/** Returns null for a default key and AIR if the configured key data cannot be read. */
	public function getKey() : ?Item{
		$config = $this->getStoredTag(self::TAG_CONFIG);
		if($config !== null && !$config instanceof CompoundTag){
			return VanillaItems::AIR();
		}
		$key = $config?->getTag(self::TAG_KEY);
		return $key === null ? null : (self::readItemTag($key) ?? VanillaItems::AIR());
	}

	public function setKey(?Item $key) : void{
		if($key !== null && ($key->isNull() || $key->getCount() > $key->getMaxStackSize())){
			throw new \InvalidArgumentException("A custom vault key must be a nonempty item stack");
		}
		$config = $this->getStoredCompound(self::TAG_CONFIG) ?? new CompoundTag();
		if($key !== null){
			$config->setTag(self::TAG_KEY, $key->nbtSerialize());
		}else{
			$config->removeTag(self::TAG_KEY);
		}
		$this->setStoredTag(self::TAG_CONFIG, $config->getCount() > 0 ? $config : null);
	}

	public function hasRewardedPlayer(string $uuid) : bool{
		$uuid = strtolower($uuid);
		$tag = $this->getStoredTag(self::TAG_REWARDED_PLAYERS);
		if($tag instanceof ListTag && ($players = $tag->cast(StringTag::class)) !== null){
			foreach($players as $player){
				if($player->getValue() === $uuid){
					return true;
				}
			}
		}
		return false;
	}

	public function rewardPlayer(string $uuid) : void{
		if(!Uuid::isValid($uuid)){
			throw new \InvalidArgumentException("Invalid rewarded player UUID");
		}
		if($this->hasRewardedPlayer($uuid)){
			return;
		}
		// Bedrock's actor IDs are stored separately and do not identify PocketMine players.
		$tag = $this->getStoredTag(self::TAG_REWARDED_PLAYERS);
		$players = ($tag instanceof ListTag ? $tag->cast(StringTag::class) : null) ?? new ListTag();
		$players->push(new StringTag(strtolower($uuid)));
		$this->setStoredTag(self::TAG_REWARDED_PLAYERS, $players);
	}

	/** @return list<Item> */
	public function getRewards() : array{
		return self::readItemList($this->getStoredTag(self::TAG_REWARDS)) ?? [];
	}

	/** @param list<Item> $items */
	public function setRewards(array $items) : void{
		$this->setStoredTag(self::TAG_REWARDS, $items !== [] ? self::writeItemList($items) : null);
	}

	/** Returns true if rewards are queued or an unreadable imported queue must be preserved. */
	public function hasPendingRewardData() : bool{
		$data = $this->getStoredTag(self::TAG_DATA);
		if($data !== null && !$data instanceof CompoundTag){
			return true;
		}
		$pending = $data?->getTag(self::TAG_PENDING_REWARDS);
		return $pending !== null && (!$pending instanceof ListTag || $pending->count() !== 0);
	}

	/** @return list<Item> */
	public function getPendingRewards() : array{
		return self::readItemList($this->getStoredCompound(self::TAG_DATA)?->getTag(self::TAG_PENDING_REWARDS)) ?? [];
	}

	/** @param list<Item> $items */
	public function setPendingRewards(array $items) : void{
		$data = $this->getStoredCompound(self::TAG_DATA) ?? new CompoundTag();
		if($items !== []){
			$data->setTag(self::TAG_PENDING_REWARDS, self::writeItemList($items));
		}else{
			$data->removeTag(self::TAG_PENDING_REWARDS);
		}
		$this->setStoredTag(self::TAG_DATA, $data->getCount() > 0 ? $data : null);
	}

	public function getDisplayItem() : ?Item{
		return self::readItemTag($this->getStoredCompound(self::TAG_DATA)?->getTag(self::TAG_DISPLAY_ITEM));
	}

	public function setDisplayItem(?Item $item) : void{
		$data = $this->getStoredCompound(self::TAG_DATA) ?? new CompoundTag();
		if($item !== null && !$item->isNull()){
			$data->setTag(self::TAG_DISPLAY_ITEM, (clone $item)->setCount(1)->nbtSerialize());
		}else{
			$data->removeTag(self::TAG_DISPLAY_ITEM);
		}
		$this->setStoredTag(self::TAG_DATA, $data->getCount() > 0 ? $data : null);
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$item = $this->getDisplayItem();
		if($item !== null && !$item->isNull()){
			$itemTag = TypeConverter::getInstance()->getItemTranslator()->toNetworkNbt($item);
			$itemTag->removeTag("tag");
			$nbt->setTag(self::TAG_DISPLAY_ITEM, $itemTag);
		}
	}
}
