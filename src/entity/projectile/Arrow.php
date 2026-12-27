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

namespace pocketmine\entity\projectile;

use pocketmine\block\Block;
use pocketmine\block\WoodenButton;
use pocketmine\data\bedrock\PotionTypeIdMap;
use pocketmine\entity\animation\ArrowShakeAnimation;
use pocketmine\entity\effect\InstantEffect;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\item\Arrow as ArrowItem;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\RayTraceResult;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\network\mcpe\EntityEventBroadcaster;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use pocketmine\world\sound\ArrowHitSound;
use function ceil;
use function max;
use function min;
use function mt_rand;

class Arrow extends Projectile{

	public static function getNetworkTypeId() : string{ return EntityIds::ARROW; }

	public const PICKUP_NONE = 0;
	public const PICKUP_ANY = 1;
	public const PICKUP_CREATIVE = 2;

	private const TAG_PICKUP = "pickup"; //TAG_Byte
	public const TAG_CRIT = "crit"; //TAG_Byte
	private const TAG_LIFE = "life"; //TAG_Short
	private const TAG_PUNCH = "PunchKnockback"; //TAG_Double
	private const TAG_POTION = "auxValue"; //TAG_Short, potion ID + 1
	private const TAG_PICKUP_ITEM_DATA = "PMMP_PickupItemData"; //TAG_Compound
	private const TAG_POTION_ID = "PotionId"; //TAG_Short
	private const TAG_PIERCE_LEVEL = "PierceLevel"; //TAG_Byte
	private const TAG_PIERCE_HITS = "PierceHits"; //TAG_Byte

	protected float $damage = 2.0;
	protected int $pickupMode = self::PICKUP_ANY;
	protected float $punchKnockback = 0.0;
	protected int $collideTicks = 0;
	protected bool $critical = false;
	private ?PotionType $potionType = null;
	private ?CompoundTag $pickupItemData = null;
	private bool $pickingUp = false;
	private int $piercingLevel = 0;
	private int $piercedEntityCount = 0;
	/** @var array<int, true> */
	private array $piercedEntities = [];

	public function __construct(Location $location, ?Entity $shootingEntity, bool $critical, ?CompoundTag $nbt = null){
		parent::__construct($location, $shootingEntity, $nbt);
		$this->setCritical($critical);
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.25, 0.25); }

	protected function getInitialDragMultiplier() : float{ return 0.01; }

	protected function getInitialGravity() : float{ return 0.05; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->pickupMode = $nbt->getByte(self::TAG_PICKUP, self::PICKUP_ANY);
		$this->critical = $nbt->getByte(self::TAG_CRIT, 0) === 1;
		$this->collideTicks = $nbt->getShort(self::TAG_LIFE, $this->collideTicks);
		$this->punchKnockback = $nbt->getDouble(self::TAG_PUNCH, 0.0);
		$this->potionType = PotionTypeIdMap::getInstance()->fromId($nbt->getShort(self::TAG_POTION_ID, -1));
		$aux = $nbt->getTag(self::TAG_POTION);
		if($this->potionType === null && $aux instanceof ShortTag){
			$this->potionType = PotionTypeIdMap::getInstance()->fromId($aux->getValue() - 1);
		}
		$itemData = $nbt->getTag(self::TAG_PICKUP_ITEM_DATA);
		$this->pickupItemData = $itemData instanceof CompoundTag ? clone $itemData : null;
		$this->setPiercingLevel($nbt->getByte(self::TAG_PIERCE_LEVEL, 0));
		$this->piercedEntityCount = max(0, min($this->piercingLevel, $nbt->getByte(self::TAG_PIERCE_HITS, 0)));
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setByte(self::TAG_PICKUP, $this->pickupMode);
		$nbt->setByte(self::TAG_CRIT, $this->critical ? 1 : 0);
		$nbt->setShort(self::TAG_LIFE, $this->collideTicks);
		if($this->punchKnockback !== 0.0){
			$nbt->setDouble(self::TAG_PUNCH, $this->punchKnockback);
		}
		if($this->potionType !== null){
			$potionId = PotionTypeIdMap::getInstance()->toId($this->potionType);
			$nbt->setShort(self::TAG_POTION_ID, $potionId);
			$nbt->setShort(self::TAG_POTION, $potionId + 1);
		}
		if($this->pickupItemData !== null){
			$nbt->setTag(self::TAG_PICKUP_ITEM_DATA, clone $this->pickupItemData);
		}
		if($this->piercingLevel > 0){
			$nbt->setByte(self::TAG_PIERCE_LEVEL, $this->piercingLevel);
			$nbt->setByte(self::TAG_PIERCE_HITS, min($this->piercingLevel, $this->piercedEntityCount));
		}
		return $nbt;
	}

	public function isCritical() : bool{
		return $this->critical;
	}

	public function setCritical(bool $value = true) : void{
		$this->critical = $value;
		$this->networkPropertiesDirty = true;
	}

	public function getResultDamage() : int{
		$damage = $this->getBaseDamage();
		if($damage < 0){
			return -1;
		}
		$base = (int) ceil($this->motion->length() * $damage);
		if($base > 0 && $this->isCritical()){
			return ($base + mt_rand(0, (int) ($base / 2) + 1));
		}else{
			return $base;
		}
	}

	public function getPunchKnockback() : float{
		return $this->punchKnockback;
	}

	public function setPunchKnockback(float $punchKnockback) : void{
		$this->punchKnockback = $punchKnockback;
	}

	public function getPotionType() : ?PotionType{
		return $this->potionType;
	}

	public function setPotionType(?PotionType $type) : void{
		$this->potionType = $type;
		$this->networkPropertiesDirty = true;
	}

	/** @internal */
	public function setPickupItem(ArrowItem $item) : void{
		$data = $item->getNamedTag();
		$this->pickupItemData = $data->getCount() > 0 ? clone $data : null;
		$this->setPotionType($item->getPotionType());
	}

	protected function onDamageEntity(Entity $target) : void{
		if($this->potionType === null || !$target instanceof Living || !$target->isAlive()){
			return;
		}
		foreach($this->potionType->getEffects() as $effect){
			$type = $effect->getType();
			if($type instanceof InstantEffect){
				if($target->isUndead()){
					$type = match($type){
						VanillaEffects::INSTANT_HEALTH() => VanillaEffects::INSTANT_DAMAGE(),
						VanillaEffects::INSTANT_DAMAGE() => VanillaEffects::INSTANT_HEALTH(),
						default => $type
					};
				}
				$type->applyEffect($target, $effect, 1.0, $this);
			}else{
				$effect->setDuration(max(1, $effect->getDuration() >> 3));
				$target->getEffects()->add($effect);
			}
		}
	}

	public function getPiercingLevel() : int{
		return $this->piercingLevel;
	}

	public function setPiercingLevel(int $level) : void{
		$this->piercingLevel = max(0, min(127, $level));
	}

	public function canCollideWith(Entity $entity) : bool{
		return !isset($this->piercedEntities[$entity->getId()]) && parent::canCollideWith($entity);
	}

	protected function canContinueAfterEntityHit() : bool{
		return $this->piercingLevel > 0 && $this->piercedEntityCount <= $this->piercingLevel;
	}

	protected function despawnsOnEntityHit() : bool{
		return !$this->canContinueAfterEntityHit();
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		if($this->closed){
			return false;
		}

		$hasUpdate = parent::entityBaseTick($tickDiff);

		if($this->blockHit !== null){
			$this->collideTicks += $tickDiff;
			if($this->collideTicks > 1200){
				$this->flagForDespawn();
				$hasUpdate = true;
			}
		}else{
			$this->collideTicks = 0;
		}

		return $hasUpdate;
	}

	protected function onHit(ProjectileHitEvent $event) : void{
		$this->broadcastSound(new ArrowHitSound());
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		$this->setCritical(false);
		$this->piercedEntities = [];
		$this->piercedEntityCount = 0;
		parent::onHitBlock($blockHit, $hitResult);
		// The supporting block can stop an arrow exactly on the button's cell boundary.
		if(!$this->isClosed() && !$this->isFlaggedForDespawn() && $blockHit->getPosition()->isValid()){
			$face = $hitResult->getHitFace();
			$button = $blockHit->getSide($face);
			if($button instanceof WoodenButton && $button->getFacing() === $face){
				$button->onEntityInside($this);
			}
		}
		$this->broadcastAnimation(new ArrowShakeAnimation($this, 7));
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		if($this->piercingLevel > 0){
			$this->piercedEntities[$entityHit->getId()] = true;
			++$this->piercedEntityCount;
		}
		parent::onHitEntity($entityHit, $hitResult);
		if(!$this->closed && !$this->canContinueAfterEntityHit()){
			$this->setCritical(false);
		}
	}

	protected function getInitialKnockbackForce() : float{
		return parent::getInitialKnockbackForce() + max(0.0, $this->punchKnockback) * 0.6;
	}

	public function getPickupMode() : int{
		return $this->pickupMode;
	}

	public function setPickupMode(int $pickupMode) : void{
		$this->pickupMode = $pickupMode;
	}

	public function onCollideWithPlayer(Player $player) : void{
		if($this->blockHit === null || $this->closed || $this->isFlaggedForDespawn() || $this->pickingUp){
			return;
		}
		$this->pickingUp = true;
		try{
			$this->tryPickup($player);
		}finally{
			$this->pickingUp = false;
		}
	}

	private function tryPickup(Player $player) : void{
		$item = VanillaItems::ARROW()->setPotionType($this->potionType);
		if($this->pickupItemData !== null){
			$item->setNamedTag(clone $this->pickupItemData);
		}
		$playerInventory = match(true){
			!$player->hasFiniteResources() => null, //arrows are not picked up in creative
			$player->getOffHandInventory()->getItem(0)->canStackWith($item) && $player->getOffHandInventory()->canAddItem($item) => $player->getOffHandInventory(),
			$player->getInventory()->canAddItem($item) => $player->getInventory(),
			default => null
		};

		$ev = new EntityItemPickupEvent($player, $this, $item, $playerInventory);
		if($player->hasFiniteResources() && $playerInventory === null){
			$ev->cancel();
		}
		if($this->pickupMode === self::PICKUP_NONE || ($this->pickupMode === self::PICKUP_CREATIVE && !$player->isCreative())){
			$ev->cancel();
		}

		$ev->call();
		if($ev->isCancelled() || $this->closed || $this->isFlaggedForDespawn() || $this->blockHit === null){
			return;
		}
		$inventory = $ev->getInventory();
		if($inventory !== null && !$inventory->canAddItem($ev->getItem())){
			return;
		}

		NetworkBroadcastUtils::broadcastEntityEvent(
			$this->getViewers(),
			fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->onPickUpItem($recipients, $player, $this)
		);

		$inventory?->addItem($ev->getItem());
		$this->flagForDespawn();
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);

		$properties->setGenericFlag(EntityMetadataFlags::CRITICAL, $this->critical);
		$potionId = $this->potionType !== null ? PotionTypeIdMap::getInstance()->toId($this->potionType) : 0;
		$properties->setShort(EntityMetadataProperties::POTION_AUX_VALUE, $potionId);
		// Metadata slot 18 is the custom display byte. Arrows use the tipped item variant.
		$properties->setByte(EntityMetadataProperties::MINECART_HAS_DISPLAY, $potionId > 4 ? $potionId + 1 : 0);
	}
}
