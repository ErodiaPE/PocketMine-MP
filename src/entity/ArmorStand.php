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

namespace pocketmine\entity;

use pocketmine\block\BlockTypeIds;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Hand;
use pocketmine\item\Armor;
use pocketmine\item\Elytra;
use pocketmine\item\Item;
use pocketmine\item\ItemBlock;
use pocketmine\item\Shield;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\player\Player;
use pocketmine\world\GameRule;
use function is_finite;

final class ArmorStand extends Entity{
	public const WIDTH = 0.5;
	public const HEIGHT = 1.975;
	public const POSE_COUNT = 13;

	private const SLOT_MAIN_HAND = 4;
	private const SLOT_OFF_HAND = 5;
	private const TAG_EQUIPMENT = "Equipment";
	private const TAG_POSE_INDEX = "PoseIndex";
	private const TAG_SLOT = "Slot";

	/** @var array<int, Item> */
	private array $equipment = [];
	private int $poseIndex = 0;
	private bool $interacting = false;

	public static function getNetworkTypeId() : string{ return EntityIds::ARMOR_STAND; }

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(self::HEIGHT, self::WIDTH);
	}

	protected function getInitialGravity() : float{ return 0.08; }

	protected function getInitialDragMultiplier() : float{ return 0.02; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->setMaxHealth(1);
		$this->setHealth(1);
		$this->networkPropertiesDirty = true;
		$poseTag = $nbt->getTag(self::TAG_POSE_INDEX);
		if($poseTag instanceof IntTag && self::isValidPose($poseTag->getValue())){
			$this->poseIndex = $poseTag->getValue();
		}
		$equipment = $nbt->getTag(self::TAG_EQUIPMENT);
		if(!$equipment instanceof ListTag){
			return;
		}
		foreach($equipment as $tag){
			$slotTag = $tag instanceof CompoundTag ? $tag->getTag(self::TAG_SLOT) : null;
			if(!$tag instanceof CompoundTag || !$slotTag instanceof ByteTag){
				continue;
			}
			$slot = $slotTag->getValue();
			if($slot < ArmorInventory::SLOT_HEAD || $slot > self::SLOT_OFF_HAND){
				continue;
			}
			$item = Item::safeNbtDeserialize($tag, "armor stand equipment");
			if(!$item->isNull()){
				$this->equipment[$slot] = $item->setCount(1);
			}
		}
	}

	public function saveNBT() : CompoundTag{
		$equipment = [];
		foreach($this->equipment as $slot => $item){
			$equipment[] = $item->nbtSerialize($slot);
		}
		return parent::saveNBT()
			->setInt(self::TAG_POSE_INDEX, $this->poseIndex)
			->setTag(self::TAG_EQUIPMENT, new ListTag($equipment));
	}

	public function canSaveWithChunk() : bool{
		return $this->isAlive() && !$this->isFlaggedForDespawn() && parent::canSaveWithChunk();
	}

	public function canBeRenamed() : bool{
		return true;
	}

	public function getPickedItem() : Item{
		$item = VanillaItems::ARMOR_STAND();
		if($this->getNameTag() !== ""){
			$item->setCustomName($this->getNameTag());
		}
		return $item;
	}

	public function getPoseIndex() : int{
		return $this->poseIndex;
	}

	private static function isValidPose(int $poseIndex) : bool{
		return $poseIndex >= 0 && $poseIndex < self::POSE_COUNT;
	}

	public function setPoseIndex(int $poseIndex) : void{
		if(!self::isValidPose($poseIndex)){
			throw new \InvalidArgumentException("Invalid armor stand pose index $poseIndex");
		}
		if($poseIndex !== $this->poseIndex){
			$this->poseIndex = $poseIndex;
			$this->networkPropertiesDirty = true;
			$this->scheduleUpdate();
		}
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::ARMOR_STAND_POSE_INDEX, $this->poseIndex);
	}

	private static function selectSlot(Item $held, Hand $hand, float $hitHeight, float $scale) : int{
		$handSlot = $hand === Hand::OFFHAND ? self::SLOT_OFF_HAND : self::SLOT_MAIN_HAND;
		if($held->isNull()){
			return match(true){
				$hitHeight >= 1.6 * $scale => ArmorInventory::SLOT_HEAD,
				$hitHeight >= 0.9 * $scale => ArmorInventory::SLOT_CHEST,
				$hitHeight >= 0.4 * $scale => ArmorInventory::SLOT_LEGS,
				$hitHeight > 0.0 => ArmorInventory::SLOT_FEET,
				default => $handSlot,
			};
		}

		return match(true){
			$held instanceof Armor => $held->getArmorSlot(),
			$held instanceof Elytra => ArmorInventory::SLOT_CHEST,
			$held instanceof Shield => self::SLOT_OFF_HAND,
			$held instanceof ItemBlock && (
				$held->getBlock()->getTypeId() === BlockTypeIds::CARVED_PUMPKIN ||
				$held->getBlock()->getTypeId() === BlockTypeIds::MOB_HEAD
			) => ArmorInventory::SLOT_HEAD,
			default => $handSlot,
		};
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if($this->interacting || $this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive() ||
			$player->isSpectator() || $player->getWorld() !== $this->getWorld() || !is_finite($clickPos->y)){
			return false;
		}

		$this->interacting = true;
		try{
			if($player->isSneaking()){
				$this->setPoseIndex(($this->poseIndex + 1) % self::POSE_COUNT);
				return true;
			}

			$hand = $player->getInteractionHand();
			$inventory = $hand->getInventory($player);
			$inventorySlot = $inventory->getHeldItemIndex();
			$held = $inventory->getItem($inventorySlot);
			$slot = self::selectSlot($held, $hand, $clickPos->y - $this->location->y, $this->getScale());
			if($held->isNull() && !isset($this->equipment[$slot])){
				$otherHand = $hand === Hand::OFFHAND ? self::SLOT_MAIN_HAND : self::SLOT_OFF_HAND;
				$slot = $hand === Hand::OFFHAND ? self::SLOT_OFF_HAND : self::SLOT_MAIN_HAND;
				if(!isset($this->equipment[$slot])){
					$slot = $otherHand;
				}
			}
			$equipped = $this->equipment[$slot] ?? null;
			if(($held->isNull() && $equipped === null) || ($held->getCount() > 1 && $equipped !== null)){
				return false;
			}

			$infiniteEquip = !$player->hasFiniteResources() && $equipped === null;
			$placed = $held->isNull() ? null : (clone $held)->setCount(1);
			$returned = $equipped !== null ? clone $equipped : (clone $held)->setCount($held->getCount() - 1);
			if($equipped !== null){
				foreach($inventory->getSlotValidators() as $validator){
					if($validator->validate($inventory, clone $returned, $inventorySlot) !== null){
						return false;
					}
				}
			}
			// Slot validators may change the selected slot or the item, or break the stand.
			if($this->isClosed() || !$this->isAlive() || $this->isFlaggedForDespawn() ||
				$player->getWorld() !== $this->getWorld() || $player->isSpectator() ||
				$player->getInteractionHand() !== $hand || $inventory->getHeldItemIndex() !== $inventorySlot ||
				!$inventory->getItem($inventorySlot)->equalsExact($held)){
				return false;
			}

			// setItem() writes the player's slot before calling listeners. Commit the stand first so
			// listeners can break it or move the returned item without leaving a second copy behind.
			if($placed === null){
				unset($this->equipment[$slot]);
			}else{
				$this->equipment[$slot] = $placed;
			}
			if(!$infiniteEquip){
				$inventory->setItem($inventorySlot, $returned);
			}
			if(!$this->isClosed() && !$this->isFlaggedForDespawn() && $this->isAlive()){
				foreach($this->getViewers() as $viewer){
					$this->sendEquipment($viewer);
				}
			}
			return true;
		}finally{
			$this->interacting = false;
		}
	}

	protected function sendSpawnPacket(Player $player) : void{
		parent::sendSpawnPacket($player);
		$this->sendEquipment($player);
	}

	private function networkItem(TypeConverter $converter, int $slot) : ItemStackWrapper{
		return ItemStackWrapper::legacy($converter->coreItemStackToNet($this->equipment[$slot] ?? VanillaItems::AIR()));
	}

	private function sendEquipment(Player $player) : void{
		$session = $player->getNetworkSession();
		$converter = $session->getTypeConverter();
		$session->sendDataPacket(MobEquipmentPacket::create($this->getId(), $this->networkItem($converter, self::SLOT_MAIN_HAND), 0, 0, ContainerIds::INVENTORY));
		$session->sendDataPacket(MobEquipmentPacket::create($this->getId(), $this->networkItem($converter, self::SLOT_OFF_HAND), 0, 0, ContainerIds::OFFHAND));
		$session->sendDataPacket(MobArmorEquipmentPacket::create(
			$this->getId(),
			$this->networkItem($converter, ArmorInventory::SLOT_HEAD),
			$this->networkItem($converter, ArmorInventory::SLOT_CHEST),
			$this->networkItem($converter, ArmorInventory::SLOT_LEGS),
			$this->networkItem($converter, ArmorInventory::SLOT_FEET),
			ItemStackWrapper::legacy($converter->coreItemStackToNet(VanillaItems::AIR()))
		));
	}

	public function setHealth(float $amount) : void{
		// A stand can be equipped and hit before its first tick.
		if($amount <= 0 && $this->justCreated && $this->isAlive()){
			$this->kill();
			return;
		}
		parent::setHealth($amount);
	}

	protected function onDeath() : void{
		parent::onDeath();
		$equipment = $this->equipment;
		$this->equipment = [];
		$damage = $this->getLastDamageCause();
		if($damage?->getCause() === EntityDamageEvent::CAUSE_VOID){
			return;
		}
		$world = $this->getWorld();
		$pos = $this->getPosition();
		$damager = $damage instanceof EntityDamageByEntityEvent ? $damage->getDamager() : null;
		if($world->isGameRuleEnabled(GameRule::DO_ENTITY_DROPS) && (!$damager instanceof Player || $damager->hasFiniteResources())){
			$world->dropItem($pos, $this->getPickedItem());
		}
		foreach($equipment as $item){
			$world->dropItem($pos, $item);
		}
		$world->broadcastPacketToViewers($pos, LevelEventPacket::create(LevelEvent::PARTICLE_ARMOR_STAND_DESTROY, 0, $pos));
		$world->broadcastPacketToViewers($pos, LevelEventPacket::create(LevelEvent::SOUND_ARMOR_STAND_BREAK, 0, $pos));
	}
}
