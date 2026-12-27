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
use pocketmine\block\Water;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\NeverSavedWithChunkEntity;
use pocketmine\entity\object\ItemEntity;
use pocketmine\event\player\PlayerFishEvent;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\fishing\FishingLoot;
use pocketmine\item\FishingRod;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\FloatMetadataProperty;
use pocketmine\player\Player;
use pocketmine\ServerProperties;
use pocketmine\utils\Random;
use pocketmine\world\particle\BubbleParticle;
use pocketmine\world\particle\WaterParticle;
use pocketmine\world\sound\WaterSplashSound;
use function cos;
use function max;
use function min;
use function mt_rand;
use function sin;
use function sqrt;
use const M_PI;

final class FishingHook extends Projectile implements NeverSavedWithChunkEntity{

	private ?int $waitTicks = null;
	private int $approachTicks = 0;
	private int $biteTicks = 0;
	private float $approachAngle = 0.0;
	private ?Item $pendingCatch = null;
	private int $pendingXp = 0;
	private bool $floating = false;
	private ?RayTraceResult $waterHit = null;
	private bool $launched = false;
	private bool $reeling = false;
	private Random $random;
	private Hand $hand;
	private int $slot;
	private Item $rod;
	private int $inventoryRevision;

	public function __construct(
		Location $location,
		Player $owner,
		private int $lureLevel,
		private int $luckLevel
	){
		$this->hand = $owner->getInteractionHand();
		$inventory = $this->hand->getInventory($owner);
		$this->slot = $inventory instanceof PlayerInventory ? $inventory->getHeldItemIndex() : 0;
		$this->rod = $inventory->getItemInHand();
		$this->inventoryRevision = $inventory->getContentsRevision();
		parent::__construct($location, $owner);
		$this->random = new Random(mt_rand());
	}

	public static function getNetworkTypeId() : string{ return EntityIds::FISHING_HOOK; }

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.25, 0.25); }
	protected function getInitialDragMultiplier() : float{ return 0.04; }
	protected function getInitialGravity() : float{ return 0.05; }

	public function canSaveWithChunk() : bool{
		return false;
	}

	public function getOwningEntity() : ?Entity{
		// A line belongs to one session. Never restore its owner by UUID after a reconnect.
		$id = $this->getOwningEntityId();
		return $id !== null ? $this->getWorld()->getEntity($id) : null;
	}

	public function hasBite() : bool{
		return $this->biteTicks > 0;
	}

	public function getHand() : Hand{
		return $this->hand;
	}

	/** @internal */
	public function launch() : bool{
		return $this->launched = $this->spawnWithLaunchEvent();
	}

	/** @internal */
	public function isUsableBy(Player $player) : bool{
		if($this->closed || $this->isFlaggedForDespawn() || !$this->isAlive() ||
			!$player->isAlive() || !$player->isConnected() || $player->isSpectator() ||
			$this->getOwningEntityId() !== $player->getId() || $this->getWorld() !== $player->getWorld() ||
			$this->location->distanceSquared($player->getPosition()) > 32 ** 2 || !$this->rod instanceof FishingRod
		){
			return false;
		}
		$inventory = $this->hand->getInventory($player);
		if($inventory instanceof PlayerInventory && $inventory->getHeldItemIndex() !== $this->slot){
			return false;
		}
		// Don't clone the held item on every tick while waiting for a bite.
		if($this->inventoryRevision !== $inventory->getContentsRevision()){
			if(!$this->rod->equalsExact($inventory->getItemInHand())){
				return false;
			}
			$this->inventoryRevision = $inventory->getContentsRevision();
		}
		return true;
	}

	public function hasMovementUpdate() : bool{
		return $this->getTargetEntityId() === null && parent::hasMovementUpdate();
	}

	protected function getCollisionCandidates(AxisAlignedBB $area) : iterable{
		if(!$this->floating){
			// Dropped items normally opt out of collisions with projectiles.
			foreach($this->getWorld()->getNearbyEntities($area, $this) as $entity){
				if($this->canCollideWith($entity)){
					yield $entity;
				}
			}
		}
	}

	public function canCollideWith(Entity $entity) : bool{
		return !$this->floating && !$this->onGround && $this->getTargetEntityId() === null && $this->canHook($entity);
	}

	private function canHook(Entity $entity) : bool{
		return !$entity->isClosed() && !$entity->isFlaggedForDespawn() && $entity->isAlive() &&
			$entity->getWorld() === $this->getWorld() && !$this->isProjectileOwner($entity) &&
			($entity instanceof ItemEntity || ($entity instanceof Living && $entity->canBeCollidedWith())) &&
			(!$entity instanceof Player || (!$entity->isSpectator() && $this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP)));
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		if($this->canHook($entityHit)){
			$this->setTargetEntity($entityHit);
		}else{
			$this->flagForDespawn();
		}
	}

	private static function getWaterSurface(Water $block) : float{
		return $block->getPosition()->y + 1 - $block->getFluidHeightPercent();
	}

	protected function calculateInterceptWithBlock(Block $block, Vector3 $start, Vector3 $end) : ?RayTraceResult{
		$this->waterHit = null;
		$solidHit = parent::calculateInterceptWithBlock($block, $start, $end);
		if(!$this->floating && ($water = $block->getWater()) !== null){
			$position = $water->getPosition();
			$bounds = new AxisAlignedBB(
				$position->x, $position->y, $position->z,
				$position->x + 1, self::getWaterSurface($water), $position->z + 1
			);
			// An outward crossing from a submerged cast is not an impact.
			$waterHit = $bounds->isVectorInside($start) ? null : $bounds->calculateIntercept($start, $end);
			if($waterHit !== null && ($solidHit === null ||
				$start->distanceSquared($waterHit->hitVector) < $start->distanceSquared($solidHit->hitVector))
			){
				return $this->waterHit = $waterHit;
			}
		}
		return $solidHit;
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		if($this->waterHit === $hitResult){
			$this->waterHit = null;
			// A hit at the side of the water has to move slightly inward before it can float.
			$this->setPosition($this->location->addVector($this->motion->normalize()->multiply(0.001)));
			$this->motion = Vector3::zero();
			$this->floating = true;
			$this->broadcastSound(new WaterSplashSound(0.2));
		}else{
			parent::onHitBlock($blockHit, $hitResult);
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$owner = $this->getOwningEntity();
		if(!$owner instanceof Player || !$this->isUsableBy($owner)){
			$this->flagForDespawn();
			return false;
		}

		if($this->getTargetEntityId() !== null){
			$target = $this->getTargetEntity();
			if($target === null || !$this->canHook($target)){
				$this->flagForDespawn();
				return false;
			}
			$this->setPosition($target->getPosition()->add(0, $target->getEyeHeight() * 0.8, 0));
			$this->motion = Vector3::zero();
		}elseif($this->blockHit === null){
			$this->tickWater($tickDiff);
		}

		parent::entityBaseTick($tickDiff);
		// Still tick to advance the bite timer or notice a player letting go of a stationary hook.
		return true;
	}

	private function tickWater(int $tickDiff) : void{
		$world = $this->getWorld();
		$water = $world->getBlock($this->location)->getWater();
		if($water === null || (!$this->floating && $this->location->y > self::getWaterSurface($water))){
			$this->onGround = false;
			if(!$this->hasGravity()){
				$this->setHasGravity(true);
				$this->networkPropertiesDirty = true;
			}
			$this->floating = false;
			$this->waitTicks = null;
			$this->approachTicks = 0;
			$this->resetBite();
			return;
		}

		$this->floating = true;
		if($this->hasGravity()){
			$this->setHasGravity(false);
			$this->networkPropertiesDirty = true;
		}
		$surface = self::getWaterSurface($water);
		if($world->getBlockAt($this->location->getFloorX(), $this->location->getFloorY() + 1, $this->location->getFloorZ())->getWater() !== null){
			// Rise through deep water without starting a catch under the surface.
			$this->motion = new Vector3(0, 0.15, 0);
			$this->waitTicks = null;
			$this->approachTicks = 0;
			$this->resetBite();
			return;
		}
		$height = max($water->getPosition()->y + 0.01, $surface - ($this->biteTicks > 0 ? 0.2 : 0.02));
		$this->motion = new Vector3(
			$this->motion->x * 0.6,
			max(-0.15, min(0.15, ($height - $this->location->y) * 0.5)),
			$this->motion->z * 0.6
		);

		if($this->biteTicks > 0){
			$this->biteTicks -= $tickDiff;
			if($this->biteTicks <= 0){
				$this->resetBite();
			}
		}elseif($this->approachTicks > 0){
			$this->approachTicks -= $tickDiff;
			if($this->approachTicks <= 0){
				$this->biteTicks = $this->random->nextRange(30, 49);
				$this->broadcastHookEvent(ActorEvent::FISH_HOOK_HOOK);
				$this->broadcastHookEvent(ActorEvent::FISH_HOOK_BUBBLE);
				$this->broadcastSound(new WaterSplashSound(0.5));
				for($i = 0; $i < 5; ++$i){
					$world->addParticle(new Vector3(
						$this->location->x + $this->random->nextSignedFloat() * 0.25,
						$surface,
						$this->location->z + $this->random->nextSignedFloat() * 0.25
					), new BubbleParticle());
				}
			}elseif(($this->approachTicks & 1) === 0){
				$this->showApproachParticles($surface);
			}
		}else{
			$this->tickWait($tickDiff);
		}
	}

	private function showApproachParticles(float $surface) : void{
		$this->approachAngle += $this->random->nextSignedFloat() * 0.12;
		$distance = $this->approachTicks / 20;
		$wakePosition = new Vector3(
			$this->location->x + cos($this->approachAngle) * $distance,
			$surface,
			$this->location->z + sin($this->approachAngle) * $distance
		);
		$world = $this->getWorld();
		if($world->getBlock($wakePosition->subtract(0, 0.1, 0))->getWater() !== null){
			$world->addParticle($wakePosition, new WaterParticle());
			if($this->random->nextBoolean()){
				$world->addParticle($wakePosition, new BubbleParticle());
			}
			$this->sendData(null, [
				EntityMetadataProperties::FISH_X => new FloatMetadataProperty($wakePosition->x),
				EntityMetadataProperties::FISH_Z => new FloatMetadataProperty($wakePosition->z)
			]);
			$this->broadcastHookEvent(ActorEvent::FISH_HOOK_POSITION);
		}
	}

	private function broadcastHookEvent(int $eventId) : void{
		NetworkBroadcastUtils::broadcastPackets($this->getViewers(), [ActorEventPacket::create($this->getId(), $eventId, 0, null)]);
	}

	private function tickWait(int $tickDiff) : void{
		$world = $this->getWorld();
		if($this->random->nextBoolean() && $world->getPotentialBlockSkyLightAt(
			$this->location->getFloorX(), $this->location->getFloorY() + 1, $this->location->getFloorZ()
		) < 15){
			return;
		}
		if($this->random->nextBoundedInt(4) === 0 && $world->isRainingAt($this->location)){
			$tickDiff *= 2;
		}
		$this->waitTicks = ($this->waitTicks ?? self::rollWaitTicks($this->random, $this->lureLevel)) - $tickDiff;
		if($this->waitTicks <= 0){
			$this->approachTicks = $this->random->nextRange(20, 59);
			$this->approachAngle = $this->random->nextFloat() * 2 * M_PI;
			$this->waitTicks = null;
			$this->broadcastHookEvent(ActorEvent::FISH_HOOK_TEASE);
		}
	}

	/** @internal */
	public static function rollWaitTicks(Random $random, int $lureLevel) : int{
		$lureLevel = max(0, $lureLevel);
		if($lureLevel >= 6){
			return 0; // No positive wait can be rolled above level V.
		}
		// The vanilla timer rerolls if the Lure reduction makes the delay non-positive.
		$reduction = $lureLevel * 100;
		return $random->nextRange(max(1, 100 - $reduction), 600 - $reduction);
	}

	private function resetBite() : void{
		$this->biteTicks = 0;
		$this->pendingCatch = null;
		$this->pendingXp = 0;
	}

	/**
	 * @internal Returns rod durability consumed, or null if reeling in was cancelled.
	 */
	public function reel(Player $player) : ?int{
		if(!$this->launched || $this->reeling || $player->getInteractionHand() !== $this->hand || !$this->isUsableBy($player)){
			return null;
		}
		$this->reeling = true;
		try{
			return $this->reelIn($player);
		}finally{
			$this->reeling = false;
		}
	}

	private function reelIn(Player $player) : ?int{
		$location = $this->getLocation();
		$world = $location->getWorld();
		$target = $this->getTargetEntity();
		$wear = $this->blockHit !== null ? 2 : 0;
		$caughtItem = null;
		$xp = 0;
		if($this->biteTicks > 0 && $world->getBlock($location)->getWater() !== null){
			if($this->pendingCatch === null){
				$this->pendingCatch = FishingLoot::roll($this->random, $world->getBiomeId($location->getFloorX(), $location->getFloorY(), $location->getFloorZ()), $this->luckLevel);
				$this->pendingXp = $this->random->nextRange(1, 6);
			}
			$caughtItem = clone $this->pendingCatch;
			$xp = $this->pendingXp;
			$wear = 1;
		}

		$event = new PlayerFishEvent($player, $this, $caughtItem, $xp);
		$event->call();
		if($event->isCancelled() || !$this->isUsableBy($player) || $world !== $this->getWorld() ||
			($caughtItem !== null && $world->getBlock($location)->getWater() === null)
		){
			return null;
		}

		$playerPosition = $player->getPosition();
		$towardsPlayer = $playerPosition->subtractVector($location);
		try{
			if($target !== null && $this->getTargetEntityId() === $target->getId() && $this->canHook($target) &&
				$target->setMotion($target->getMotion()->addVector($towardsPlayer->multiply(0.1)))
			){
				$wear = $target instanceof ItemEntity ? 3 : 5;
			}
			$item = $event->getCaughtItem();
			if($item !== null && !$item->isNull()){
				$drop = new ItemEntity($location, $item, fromFishing: true);
				$drop->setMotion($towardsPlayer->multiply(0.1)->add(0, sqrt($towardsPlayer->length()) * 0.08, 0));
				$drop->spawnToAll();
			}
			if($event->getXpDropAmount() > 0){
				$world->dropExperience($playerPosition->add(0, 0.5, 0), $event->getXpDropAmount());
			}
		}finally{
			if(!$this->closed){
				$this->flagForDespawn();
			}
		}
		return $wear;
	}
}
