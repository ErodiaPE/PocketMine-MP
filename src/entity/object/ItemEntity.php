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

namespace pocketmine\entity\object;

use pocketmine\block\BubbleColumn;
use pocketmine\block\Lava;
use pocketmine\entity\animation\ItemEntityStackSizeChangeAnimation;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\entity\ItemDespawnEvent;
use pocketmine\event\entity\ItemMergeEvent;
use pocketmine\event\entity\ItemSpawnEvent;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\EntityEventBroadcaster;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\AddItemActorPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\player\Player;
use pocketmine\timings\Timings;
use function abs;
use function asort;
use function count;
use function floatval;
use function max;
use function min;
use function shuffle;
use const SORT_NUMERIC;

class ItemEntity extends Entity{

	private const TAG_HEALTH = "Health"; //TAG_Short
	private const TAG_AGE = "Age"; //TAG_Short
	private const TAG_PICKUP_DELAY = "PickupDelay"; //TAG_Short
	private const TAG_OWNER = "Owner"; //TAG_String
	private const TAG_THROWER = "Thrower"; //TAG_String
	public const TAG_ITEM = "Item"; //TAG_Compound

	public static function getNetworkTypeId() : string{ return EntityIds::ITEM; }

	public const MERGE_CHECK_PERIOD = 2; //0.1 seconds
	private const MERGE_CHECK_PERIOD_SAME_BLOCK = 40; //2 seconds
	public const DEFAULT_DESPAWN_DELAY = 6000; //5 minutes
	public const NEVER_DESPAWN = -1;
	public const MAX_DESPAWN_DELAY = 32767 + self::DEFAULT_DESPAWN_DELAY; //max value storable by mojang NBT :(

	protected string $owner = "";
	protected string $thrower = "";
	protected int $pickupDelay = 0;
	private int $lastMovementTick = -1;
	private bool $pickupInProgress = false;
	private bool $floatingResting = false;
	protected int $despawnDelay = self::DEFAULT_DESPAWN_DELAY;
	protected Item $item;

	private ?Vector3 $lastMergeCheckBlock = null;

	public function __construct(Location $location, Item $item, ?CompoundTag $nbt = null, private bool $fromFishing = false){
		if($item->isNull()){
			throw new \InvalidArgumentException("Item entity must have a non-air item with a count of at least 1");
		}
		$this->item = clone $item;
		parent::__construct($location, $nbt);
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.25, 0.25); }

	protected function getInitialDragMultiplier() : float{ return 0.02; }

	protected function getInitialGravity() : float{ return 0.04; }

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->setMaxHealth(5);
		$this->setHealth($nbt->getShort(self::TAG_HEALTH, (int) $this->getHealth()));

		$age = $nbt->getShort(self::TAG_AGE, 0);
		if($age === -32768){
			$this->despawnDelay = self::NEVER_DESPAWN;
		}else{
			$this->despawnDelay = max(0, self::DEFAULT_DESPAWN_DELAY - $age);
		}
		$this->pickupDelay = $nbt->getShort(self::TAG_PICKUP_DELAY, $this->pickupDelay);
		$this->owner = $nbt->getString(self::TAG_OWNER, $this->owner);
		$this->thrower = $nbt->getString(self::TAG_THROWER, $this->thrower);
	}

	protected function onFirstUpdate(int $currentTick) : void{
		(new ItemSpawnEvent($this))->call(); //this must be called before EntitySpawnEvent, to maintain backwards compatibility
		parent::onFirstUpdate($currentTick);
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		if($this->closed){
			return false;
		}

		Timings::$itemEntityBaseTick->startTiming();
		try{

			$hasUpdate = parent::entityBaseTick($tickDiff);

			if($this->isFlaggedForDespawn()){
				return $hasUpdate;
			}

			if($this->pickupDelay !== self::NEVER_DESPAWN && $this->pickupDelay > 0){ //Infinite delay
				$hasUpdate = true;
				$this->pickupDelay -= $tickDiff;
				if($this->pickupDelay < 0){
					$this->pickupDelay = 0;
				}
			}

			if($this->shouldCheckMerge()){
				$mergeable = [$this]; //in case the merge target ends up not being this
				$mergeTarget = $this;
				foreach($this->getWorld()->getNearbyEntities($this->boundingBox->expandedCopy(0.5, 0.5, 0.5), $this) as $entity){
					if(!$entity instanceof ItemEntity || $entity->isFlaggedForDespawn()){
						continue;
					}

					if($entity->isMergeable($this)){
						$mergeable[] = $entity;
						if($entity->item->getCount() > $mergeTarget->item->getCount()){
							$mergeTarget = $entity;
						}
					}
				}
				foreach($mergeable as $itemEntity){
					if($itemEntity !== $mergeTarget){
						$itemEntity->tryMergeInto($mergeTarget);
					}
				}
			}

			if(!$this->isFlaggedForDespawn() && $this->despawnDelay !== self::NEVER_DESPAWN){
				$hasUpdate = true;
				$this->despawnDelay -= $tickDiff;
				if($this->despawnDelay <= 0){
					$ev = new ItemDespawnEvent($this);
					$ev->call();
					if($ev->isCancelled()){
						$this->despawnDelay = self::DEFAULT_DESPAWN_DELAY;
					}else{
						$this->flagForDespawn();
					}
				}
			}

			return $hasUpdate;
		}finally{
			Timings::$itemEntityBaseTick->stopTiming();
		}
	}

	/**
	 * Looking for nearby items is expensive if there are lots of entities around, so moving items only do it if they
	 * reached another block, or once in a while. They also do it when they stop moving.
	 */
	private function shouldCheckMerge() : bool{
		if($this->despawnDelay === self::NEVER_DESPAWN || !$this->isMergeCandidate()){
			return false;
		}
		if(!$this->hasMovementUpdate()){
			$check = $this->lastMergeCheckBlock !== null;
			$this->lastMergeCheckBlock = null;
			return $check;
		}
		if($this->despawnDelay % self::MERGE_CHECK_PERIOD !== 0){
			return false;
		}
		$block = $this->location->floor();
		if($this->lastMergeCheckBlock !== null && $block->equals($this->lastMergeCheckBlock) && $this->despawnDelay % self::MERGE_CHECK_PERIOD_SAME_BLOCK !== 0){
			return false;
		}
		$this->lastMergeCheckBlock = $block;
		return true;
	}

	private function isMergeCandidate() : bool{
		return !$this->pickupInProgress && !$this->isClosed() && !$this->isFlaggedForDespawn() && $this->isAlive() &&
			$this->pickupDelay !== self::NEVER_DESPAWN && $this->item->getCount() < $this->item->getMaxStackSize();
	}

	/**
	 * Returns whether this item entity can merge with the given one.
	 */
	public function isMergeable(ItemEntity $entity) : bool{
		if(!$this->isMergeCandidate() || !$entity->isMergeCandidate()){
			return false;
		}
		$item = $entity->item;
		return $entity !== $this && $item->canStackWith($this->item) && $item->getCount() + $this->item->getCount() <= $item->getMaxStackSize();
	}

	/**
	 * Attempts to merge this item entity into the given item entity. Returns true if it was successful.
	 */
	public function tryMergeInto(ItemEntity $consumer) : bool{
		if(!$this->isMergeable($consumer)){
			return false;
		}

		$ev = new ItemMergeEvent($this, $consumer);
		$ev->call();

		if($ev->isCancelled() || !$this->isMergeable($consumer)){
			return false;
		}

		$this->flagForDespawn();
		$consumer->setStackSize($consumer->item->getCount() + $this->item->getCount());
		$consumer->pickupDelay = max($consumer->pickupDelay, $this->pickupDelay);
		$consumer->despawnDelay = max($consumer->despawnDelay, $this->despawnDelay);

		return true;
	}

	public function hasMovementUpdate() : bool{
		return $this->forceMovementUpdate ||
			floatval($this->motion->x) !== 0.0 ||
			floatval($this->motion->y) !== 0.0 ||
			floatval($this->motion->z) !== 0.0 ||
			(!$this->onGround && !$this->floatingResting);
	}

	protected function tryChangeMovement() : void{
		$this->floatingResting = false;
		$this->checkObstruction($this->location->x, $this->location->y, $this->location->z);
		if($this->applyLiquidBuoyancy()){
			return;
		}
		parent::tryChangeMovement();
	}

	/**
	 * Floats items to the surface of water (and fire-proof items in lava), matching Bedrock buoyancy.
	 */
	private function applyLiquidBuoyancy() : bool{
		if(!$this->gravityEnabled){
			return false;
		}
		$world = $this->getWorld();
		$x = $this->location->getFloorX();
		$y = $this->location->getFloorY();
		$z = $this->location->getFloorZ();
		$block = $world->getBlockAt($x, $y, $z);

		$liquid = $block->getWater();
		$inLava = false;
		if($liquid === null){
			if($this->isFireProof() && $block instanceof Lava){
				$liquid = $block;
				$inLava = true;
			}else{
				return false;
			}
		}

		$above = $world->getBlockAt($x, $y + 1, $z);
		$continuous = $inLava
			? $above instanceof Lava
			: ($above->getWater() !== null || $above instanceof BubbleColumn);
		$buoyancyLine = $this->location->y + 1 / 9;
		$depth = $continuous ? 1.0 : ($y + 1.0 - $liquid->getFluidHeightPercent()) - $buoyancyLine;
		if($depth <= 0.0){
			return false;
		}

		$this->resetFallDistance();
		$hDrag = $inLava ? 0.95 : 0.99;
		$mX = $this->motion->x * $hDrag;
		$mZ = $this->motion->z * $hDrag;
		$mY = $this->motion->y;

		if($mY < 0.0){
			$mY = $mY * 0.8 + ($inLava ? 0.01 : 0.015);
		}elseif($mY < 0.06){
			$mY = min(0.06, $mY + ($inLava ? 0.005 : 0.008));
		}
		if(!$continuous && $depth < 0.08){
			$mY = min($mY, $depth * 0.5);
		}

		$atSurface = (!$continuous && $depth < 0.005 && abs($mY) < 0.005) || ($this->isCollidedVertically && !$this->onGround);
		if($atSurface && abs($mX) < 0.001 && abs($mZ) < 0.001 && $liquid->getFlowVector()->lengthSquared() === 0.0){
			$this->floatingResting = true;
			$this->motion = Vector3::zero();
			return true;
		}

		$this->motion = new Vector3($mX, $mY, $mZ);
		return true;
	}

	protected function applyDragBeforeGravity() : bool{
		return true;
	}

	public function canSaveWithChunk() : bool{
		return !$this->isFlaggedForDespawn() && !$this->item->isNull() && parent::canSaveWithChunk();
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setTag(self::TAG_ITEM, $this->item->nbtSerialize());
		$nbt->setShort(self::TAG_HEALTH, (int) $this->getHealth());
		if($this->despawnDelay === self::NEVER_DESPAWN){
			$age = -32768;
		}else{
			$age = self::DEFAULT_DESPAWN_DELAY - $this->despawnDelay;
		}
		$nbt->setShort(self::TAG_AGE, $age);
		$nbt->setShort(self::TAG_PICKUP_DELAY, $this->pickupDelay);
		$nbt->setString(self::TAG_OWNER, $this->owner);
		$nbt->setString(self::TAG_THROWER, $this->thrower);

		return $nbt;
	}

	public function getItem() : Item{
		return $this->item;
	}

	public function isFireProof() : bool{
		return $this->item->isFireProof();
	}

	public function canCollideWith(Entity $entity) : bool{
		return false;
	}

	public function canBeCollidedWith() : bool{
		return false;
	}

	public function getPickupDelay() : int{
		return $this->pickupDelay;
	}

	public function setPickupDelay(int $delay) : void{
		$this->pickupDelay = $delay;
	}

	/**
	 * Returns the number of ticks left before this item will despawn. If -1, the item will never despawn.
	 */
	public function getDespawnDelay() : int{
		return $this->despawnDelay;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function setDespawnDelay(int $despawnDelay) : void{
		if(($despawnDelay < 0 || $despawnDelay > self::MAX_DESPAWN_DELAY) && $despawnDelay !== self::NEVER_DESPAWN){
			throw new \InvalidArgumentException("Despawn ticker must be in range 0 ... " . self::MAX_DESPAWN_DELAY . " or " . self::NEVER_DESPAWN . ", got $despawnDelay");
		}
		$this->despawnDelay = $despawnDelay;
	}

	public function getOwner() : string{
		return $this->owner;
	}

	public function setOwner(string $owner) : void{
		$this->owner = $owner;
	}

	public function getThrower() : string{
		return $this->thrower;
	}

	public function setThrower(string $thrower) : void{
		$this->thrower = $thrower;
	}

	protected function sendSpawnPacket(Player $player) : void{
		$networkSession = $player->getNetworkSession();
		$networkSession->sendDataPacket(AddItemActorPacket::create(
			$this->getId(), //TODO: entity unique ID
			$this->getId(),
			ItemStackWrapper::legacy($networkSession->getTypeConverter()->coreItemStackToNet($this->getItem())),
			$this->location->asVector3(),
			$this->getMotion(),
			$this->getAllNetworkData(),
			$this->fromFishing
		));
	}

	public function setStackSize(int $newCount) : void{
		if($newCount <= 0){
			throw new \InvalidArgumentException("Stack size must be at least 1");
		}
		$this->item->setCount($newCount);
		$this->broadcastAnimation(new ItemEntityStackSizeChangeAnimation($this, $newCount));
	}

	public function getOffsetPosition(Vector3 $vector3) : Vector3{
		return $vector3->add(0, 0.125, 0);
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		parent::move($dx, $dy, $dz);
		$this->lastMovementTick = $this->lastUpdate;
	}

	/**
	 * Reserve this stack across synchronous pickup events and inventory notifications.
	 * @internal
	 */
	final public function beginPickup() : bool{
		if($this->pickupInProgress || $this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive()){
			return false;
		}
		$this->pickupInProgress = true;
		return true;
	}

	/** @internal */
	final public function endPickup() : void{
		$this->pickupInProgress = false;
	}

	public function onCollideWithPlayer(Player $player) : void{
		// The delay can expire between two players' updates during the same tick.
		$delay = $this->getPickupDelay();
		if($delay === 0 || ($delay > 0 && $delay <= $player->lastUpdate - $this->lastUpdate)){
			$this->getWorld()->queueItemPickup($this, $player);
		}
	}

	/**
	 * @internal
	 * @param array<int, Player> $players
	 */
	public function pickUpByNearestPlayer(array $players, ?int $currentTick = null) : void{
		if($this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive() || $this->getPickupDelay() !== 0){
			return;
		}

		$world = $this->getWorld();
		$range = $this->boundingBox->expandedCopy(1, 0.5, 1);
		if($currentTick === $this->lastMovementTick && count($players) < count($world->getPlayers())){
			//The drop may have moved into reach after a closer player already checked collisions.
			foreach($world->getNearbyEntities($range, $this) as $entity){
				if($entity instanceof Player){
					$players[$entity->getId()] = $entity;
				}
			}
		}

		if(count($players) > 1){
			//asort() is stable. Randomize the input so exact ties don't favour the first player to join.
			shuffle($players);
			$distances = [];
			foreach($players as $key => $player){
				if(!$player->isClosed() && $player->getWorld() === $world){
					$distances[$key] = $this->location->distanceSquared($player->location);
				}
			}
			asort($distances, SORT_NUMERIC);
			$ordered = [];
			foreach($distances as $key => $_){
				$ordered[] = $players[$key];
			}
			$players = $ordered;
		}

		foreach($players as $player){
			if(!$this->canBePickedUpBy($player, $range)){
				continue;
			}
			if(!$this->beginPickup()){
				return;
			}
			try{
				$this->tryPickup($player);
			}finally{
				$this->endPickup();
			}
			if($this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive() || $this->getPickupDelay() !== 0 || $this->getWorld() !== $world){
				return;
			}
			//A plugin may have moved the drop while cancelling a pickup.
			$range = $this->boundingBox->expandedCopy(1, 0.5, 1);
		}
	}

	private function canBePickedUpBy(Player $player, AxisAlignedBB $range) : bool{
		return !$player->isClosed() && $player->spawned && $player->isConnected() && $player->isAlive() &&
			!$player->isFlaggedForDespawn() && !$player->isSpectator() && $player->getWorld() === $this->getWorld() &&
			$range->intersectsWith($player->getBoundingBox());
	}

	private function tryPickup(Player $player) : void{
		$item = $this->getItem();
		$playerInventory = match(true){
			$player->getOffHandInventory()->getItem(0)->canStackWith($item) && $player->getOffHandInventory()->getAddableItemQuantity($item) > 0 => $player->getOffHandInventory(),
			$player->getInventory()->getAddableItemQuantity($item) > 0 => $player->getInventory(),
			default => null
		};

		$full = $playerInventory === null && $player->hasFiniteResources();
		$hasHandlers = EntityItemPickupEvent::hasHandlers();
		if($full && !$hasHandlers){
			return;
		}

		$ev = new EntityItemPickupEvent($player, $this, $item, $playerInventory);
		if($full){
			$ev->cancel();
		}

		$ev->call();
		if($ev->isCancelled() || $this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive() || $this->getPickupDelay() !== 0 ||
			($hasHandlers && !$this->canBePickedUpBy($player, $this->boundingBox->expandedCopy(1, 0.5, 1)))){
			return;
		}

		NetworkBroadcastUtils::broadcastEntityEvent(
			$this->getViewers(),
			fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->onPickUpItem($recipients, $player, $this)
		);

		$this->flagForDespawn();
		$inventory = $ev->getInventory();
		if($inventory !== null){
			foreach($inventory->addItem($ev->getItem()) as $remains){
				$this->getWorld()->dropItem($this->location, $remains, new Vector3(0, 0, 0));
			}
		}
	}
}
