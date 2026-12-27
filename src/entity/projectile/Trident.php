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
use pocketmine\block\LightningRod;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\inventory\Hand;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\Trident as TridentItem;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\EntityEventBroadcaster;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\player\Player;
use pocketmine\world\sound\TridentHitBlockSound;
use pocketmine\world\sound\TridentHitEntitySound;
use pocketmine\world\sound\TridentReturnSound;
use function atan2;
use function cos;
use function min;
use function sin;
use function sqrt;
use const M_PI;

class Trident extends Projectile{

	public const TAG_ITEM = "Trident"; //TAG_Compound
	protected const TAG_SPAWNED_IN_CREATIVE = "isCreative"; //TAG_Byte
	private const TAG_CAN_COLLIDE = "CanCollideWithEntities"; //TAG_Byte
	private const TAG_RETURNING = "ReturningWithLoyalty"; //TAG_Byte
	private const TAG_FAVORED_SLOT = "favoredSlot"; //TAG_Int
	private const OFFHAND_SLOT = -2;
	private const RETURN_DELAY_TICKS = 5;
	private const PICKUP_RETRY_TICKS = 10;

	public const THROW_DAMAGE = 8.0;

	public static function getNetworkTypeId() : string{ return EntityIds::THROWN_TRIDENT; }

	protected Item $item;

	protected float $damage = self::THROW_DAMAGE;

	protected bool $canCollide = true;

	protected bool $spawnedInCreative = false;
	private bool $returning = false;
	private int $favoredSlot = -1;
	private int $ticksOnBlock = 0;
	private int $nextPickupAttempt = 0;
	private bool $pickingUp = false;

	public function __construct(
		Location $location,
		Item $item,
		?Entity $shootingEntity,
		?CompoundTag $nbt = null
	){
		if($item->isNull()){
			throw new \InvalidArgumentException("Trident must have a count of at least 1");
		}
		$this->item = clone $item;
		parent::__construct($location, $shootingEntity, $nbt);
		if($shootingEntity instanceof Player){
			$this->spawnedInCreative = !$shootingEntity->hasFiniteResources();
			$this->favoredSlot = $shootingEntity->getInteractionHand() === Hand::OFFHAND ? self::OFFHAND_SLOT : $shootingEntity->getInventory()->getHeldItemIndex();
		}
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.35, 0.25); }

	protected function getInitialDragMultiplier() : float{ return 0.01; }

	protected function getInitialGravity() : float{ return 0.05; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->spawnedInCreative = $nbt->getByte(self::TAG_SPAWNED_IN_CREATIVE, 0) === 1;
		$this->canCollide = $nbt->getByte(self::TAG_CAN_COLLIDE, 1) === 1;
		$this->favoredSlot = $nbt->getInt(self::TAG_FAVORED_SLOT, -1);
		$this->returning = $nbt->getByte(self::TAG_RETURNING, 0) === 1 && $this->getLoyaltyLevel() > 0;
		if($this->returning){
			$this->setHasGravity(false);
			$this->blockHit = null;
			$this->motion = Vector3::zero();
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setTag(self::TAG_ITEM, $this->item->nbtSerialize());
		$nbt->setByte(self::TAG_SPAWNED_IN_CREATIVE, $this->spawnedInCreative ? 1 : 0);
		$nbt->setByte(self::TAG_CAN_COLLIDE, $this->canCollide ? 1 : 0);
		$nbt->setByte(self::TAG_RETURNING, $this->returning ? 1 : 0);
		$nbt->setInt(self::TAG_FAVORED_SLOT, $this->favoredSlot);
		return $nbt;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		if($this->closed){
			return false;
		}
		if(!$this->isFlaggedForDespawn() && ($loyalty = $this->getLoyaltyLevel()) > 0){
			$this->ticksOnBlock = $this->blockHit !== null ? $this->ticksOnBlock + $tickDiff : 0;
			if(!$this->returning && (!$this->canCollide || $this->ticksOnBlock >= self::RETURN_DELAY_TICKS || $this->location->y <= $this->getWorld()->getMinY() - 15)){
				$this->returning = true;
				$this->networkPropertiesDirty = true;
				$this->blockHit = null;
				$this->setHasGravity(false);
				$this->broadcastSound(new TridentReturnSound());
			}
			if($this->returning){
				$this->updateLoyaltyReturn($loyalty);
			}
		}

		return !$this->closed && (parent::entityBaseTick($tickDiff) || $this->returning || $this->ticksOnBlock > 0);
	}

	private function getLoyaltyLevel() : int{
		return $this->hasProjectileOwner() ? $this->item->getEnchantmentLevel(VanillaEnchantments::LOYALTY()) : 0;
	}

	private function updateLoyaltyReturn(int $loyalty) : void{
		$owner = $this->getOwningEntity();
		if($owner === null || $owner->getWorld() !== $this->getWorld() || ($owner instanceof Player && !$owner->isConnected())){
			$this->motion = Vector3::zero();
			return;
		}

		if(!$owner->isAlive() || ($owner instanceof Player && $owner->isSpectator())){
			$this->flagForDespawn();
			if(!$this->spawnedInCreative){
				$this->getWorld()->dropItem($this->location, $this->item);
			}
			return;
		}

		$target = $owner->getEyePos();
		$distanceSquared = $this->location->distanceSquared($target);
		if($distanceSquared < 2.25 && ($distanceSquared < 1.0 || $this->nextPickupAttempt > 0)){
			if(!$owner instanceof Player){
				$this->flagForDespawn();
				return;
			}
			if($this->ticksLived >= $this->nextPickupAttempt){
				$this->nextPickupAttempt = $this->ticksLived + self::PICKUP_RETRY_TICKS;
				$this->pickup($owner);
				if($this->closed || $this->isFlaggedForDespawn()){
					return;
				}
			}
			$angle = $this->ticksLived / 6;
			$target = $target->add(cos($angle), 0, sin($angle));
		}

		$delta = $target->subtractVector($this->location);
		$this->motion = $delta->normalize()->multiply(min($delta->length(), $loyalty * 5 / 6));
	}

	public function attack(EntityDamageEvent $source) : void{
		if($source->getCause() === EntityDamageEvent::CAUSE_VOID && $this->getLoyaltyLevel() > 0){
			$source->cancel();
			return;
		}
		parent::attack($source);
	}

	protected function tryChangeMovement() : void{
		if(!$this->returning){
			parent::tryChangeMovement();
		}
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		if(!$this->returning){
			parent::move($dx, $dy, $dz);
			return;
		}
		$this->setPositionAndRotation(
			$this->location->add($dx, $dy, $dz),
			atan2($dx, $dz) * 180 / M_PI,
			atan2($dy, sqrt($dx ** 2 + $dz ** 2)) * 180 / M_PI
		);
	}

	protected function despawnsOnEntityHit() : bool{
		return false;
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		parent::onHitEntity($entityHit, $hitResult);
		if($this->closed || $this->isFlaggedForDespawn()){
			return;
		}

		$this->canCollide = false;
		$this->broadcastSound(new TridentHitEntitySound());
		$this->setMotion(new Vector3($this->motion->x * -0.01, $this->motion->y * -0.1, $this->motion->z * -0.01));
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		parent::onHitBlock($blockHit, $hitResult);
		if($this->closed || $this->isFlaggedForDespawn()){
			return;
		}
		$this->canCollide = true;
		$this->broadcastSound(new TridentHitBlockSound());
		if($blockHit instanceof LightningRod && $this->getWorld()->isRaining()){
			$this->tryChannelLightningRod($blockHit->getPosition()->add(0.5, 0, 0.5));
		}
	}

	protected function getWeaponEnchantmentDamage(Entity $target) : float{
		return TridentItem::getImpalingDamage($this->item, $target);
	}

	protected function onDamageEntity(Entity $target) : void{
		$world = $this->getWorld();
		if($this->item->hasEnchantment(VanillaEnchantments::CHANNELING()) && $target->getWorld() === $world &&
			$world->isThundering() && $world->isRainingAt($target->getPosition())
		){
			$world->strikeLightning($target->getPosition(), $this->getChannelingSource());
		}
	}

	private function getChannelingSource() : ?Entity{
		// Preserve attribution to an offline thrower when checking PvP for nearby targets.
		return $this->getOwningEntity() ?? ($this->hasProjectileOwner() ? $this : null);
	}

	private function tryChannelLightningRod(Vector3 $position) : void{
		if(!$this->item->hasEnchantment(VanillaEnchantments::CHANNELING())){
			return;
		}
		$world = $this->getWorld();
		$x = $position->getFloorX();
		$z = $position->getFloorZ();
		$highest = $world->getHighestBlockAt($x, $z);
		if($highest !== null){
			for($y = $position->getFloorY() + 1; $y <= $highest; ++$y){
				if($world->getBlockAt($x, $y, $z)->blocksDirectSkyLight()){
					return;
				}
			}
		}
		$world->strikeLightning($position, $this->getChannelingSource());
	}

	public function getItem() : Item{
		return clone $this->item;
	}

	public function setItem(Item $item) : void{
		if($item->isNull()){
			throw new \InvalidArgumentException("Trident must have a count of at least 1");
		}
		if($this->item->hasEnchantments() !== $item->hasEnchantments()){
			$this->networkPropertiesDirty = true;
		}
		$this->item = clone $item;
		if($this->returning && $this->getLoyaltyLevel() <= 0){
			$this->returning = false;
			$this->setHasGravity();
			$this->networkPropertiesDirty = true;
		}
	}

	public function canCollideWith(Entity $entity) : bool{
		return !$this->returning && $this->canCollide && !$this->isProjectileOwner($entity) && parent::canCollideWith($entity);
	}

	public function onCollideWithPlayer(Player $player) : void{
		if(!$this->returning && $this->blockHit !== null &&
			(!$this->spawnedInCreative || ($this->isProjectileOwner($player) && $player->isCreative())) &&
			($this->getLoyaltyLevel() <= 0 || $this->isProjectileOwner($player))
		){
			$this->pickup($player);
		}
	}

	private function pickup(Player $player) : void{
		if($this->pickingUp || $this->closed || $this->isFlaggedForDespawn()){
			return;
		}
		$this->pickingUp = true;
		$playerInventory = $player->getInventory();
		$destination = $this->returning && $this->favoredSlot === self::OFFHAND_SLOT &&
			$player->getServer()->getExperiments()->isEnabled(BedrockExperiments::OFFHAND_PARITY) &&
			$player->getOffHandInventory()->isSlotEmpty(0) ? $player->getOffHandInventory() : $playerInventory;
		$ev = new EntityItemPickupEvent($player, $this, $this->getItem(), $destination);
		if($this->spawnedInCreative || !$destination->canAddItem($ev->getItem())){
			$ev->cancel();
		}
		try{
			$ev->call();
			if($this->isClosed() || $this->isFlaggedForDespawn()){
				return;
			}
			if(!$this->spawnedInCreative){
				$inventory = $ev->getInventory();
				$item = $ev->getItem();
				if($ev->isCancelled() || ($inventory !== null && !$inventory->canAddItem($item))){
					return;
				}
				if($this->returning && $inventory === $playerInventory && $item->getCount() <= $item->getMaxStackSize() &&
					$playerInventory->isHotbarSlot($this->favoredSlot) &&
					$playerInventory->getItem($this->favoredSlot)->isNull()
				){
					$playerInventory->setItem($this->favoredSlot, $item);
				}else{
					$inventory?->addItem($item);
				}
			}
			//even if the item was not actually picked up, the animation must be displayed.
			NetworkBroadcastUtils::broadcastEntityEvent(
				$this->getViewers(),
				fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->onPickUpItem($recipients, $player, $this)
			);
			$this->flagForDespawn();
		}finally{
			$this->pickingUp = false;
		}
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);

		$properties->setGenericFlag(EntityMetadataFlags::ENCHANTED, $this->item->hasEnchantments());
		$properties->setGenericFlag(EntityMetadataFlags::SHOW_TRIDENT_ROPE, $this->returning);
	}
}
