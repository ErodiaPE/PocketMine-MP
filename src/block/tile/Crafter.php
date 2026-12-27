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

use pocketmine\block\inventory\CrafterInventory;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\world\World;
use function max;

class Crafter extends Spawnable implements Container, Nameable{
	use ContainerTrait;
	use RedstonePulseQueueTrait;
	use NameableTrait {
		addAdditionalSpawnData as addNameSpawnData;
	}

	private const TAG_DISABLED_SLOTS = "disabled_slots";
	private const TAG_CRAFTING_TICKS = "crafting_ticks_remaining";

	private CrafterInventory $inventory;
	private int $craftingEndTick = 0;

	public function __construct(World $world, Vector3 $pos){
		parent::__construct($world, $pos);
		$this->inventory = new CrafterInventory($this->position);
	}

	public function readSaveData(CompoundTag $nbt) : void{
		$this->loadItems($nbt);
		$this->loadName($nbt);
		$this->loadRedstonePulses($nbt);

		$this->inventory->setDisabledSlots($nbt->getShort(self::TAG_DISABLED_SLOTS, 0));
		$remaining = $nbt->getInt(self::TAG_CRAFTING_TICKS, 0);
		$this->craftingEndTick = 0;
		if($remaining > 0){
			$world = $this->position->getWorld();
			$this->craftingEndTick = $world->getServer()->getTick() + $remaining;
			$world->scheduleDelayedBlockUpdate($this->position, $remaining);
		}
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		$this->saveItems($nbt);
		$this->saveName($nbt);

		$nbt->setShort(self::TAG_DISABLED_SLOTS, $this->inventory->getDisabledSlots());
		$nbt->setInt(self::TAG_CRAFTING_TICKS, $this->getRemainingCraftingTicks());
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$this->addNameSpawnData($nbt);
		$this->addCrafterSpawnData($nbt);
	}

	private function addCrafterSpawnData(CompoundTag $nbt) : void{
		$nbt->setShort(self::TAG_DISABLED_SLOTS, $this->inventory->getDisabledSlots());
		$nbt->setInt(self::TAG_CRAFTING_TICKS, $this->getRemainingCraftingTicks());
	}

	private function getRemainingCraftingTicks() : int{
		return $this->craftingEndTick > 0 ? max(0, $this->craftingEndTick - $this->position->getWorld()->getServer()->getTick()) : 0;
	}

	public function isCraftingAt(int $tick) : bool{
		return $tick < $this->craftingEndTick;
	}

	public function startCraftingAnimation(int $tick) : void{
		$this->craftingEndTick = $tick + 6;
		$this->clearSpawnCompoundCache();
	}

	public function scheduleCraftingAnimationEnd(int $tick) : void{
		if($this->isCraftingAt($tick)){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, $this->craftingEndTick - $tick);
		}
	}

	public function createDisabledSlotsUpdatePacket() : BlockActorDataPacket{
		$nbt = CompoundTag::create();
		$this->addCrafterSpawnData($nbt);
		return BlockActorDataPacket::create(BlockPosition::fromVector3($this->position), new CacheableNbt($nbt));
	}

	public function setSlotDisabled(int $slot, bool $disabled) : bool{
		$before = $this->inventory->getDisabledSlots();
		if($this->isClosed() || !$this->position->isValid() || !$this->inventory->setSlotDisabled($slot, $disabled)){
			return false;
		}

		if($before !== $this->inventory->getDisabledSlots()){
			$this->clearSpawnCompoundCache();
			$world = $this->position->getWorld();
			$world->broadcastPacketToViewers($this->position, $this->createDisabledSlotsUpdatePacket());
			$world->notifyComparatorUpdate($this->position);
		}
		return true;
	}

	public function close() : void{
		if(!$this->closed){
			$this->inventory->removeAllViewers();

			parent::close();
		}
	}

	public function getDefaultName() : string{
		return "Crafter";
	}

	public function getInventory() : CrafterInventory{
		return $this->inventory;
	}

	public function getRealInventory() : CrafterInventory{
		return $this->inventory;
	}
}
