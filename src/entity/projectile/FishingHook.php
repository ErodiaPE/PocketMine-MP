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
use pocketmine\event\player\PlayerFishEvent;
use pocketmine\inventory\Hand;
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
	private bool $launched = false;
	private bool $reeling = false;
	private Random $random;
	private Hand $hand = Hand::MAINHAND;

	public function __construct(
		Location $location,
		Player $owner,
		private int $lureLevel,
		private int $luckLevel
	){
		$this->hand = $owner->getInteractionHand();
		parent::__construct($location, $owner);
		$this->random = new Random(mt_rand());
	}

	public static function getNetworkTypeId() : string{ return EntityIds::FISHING_HOOK; }

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(0.15, 0.15); }
	protected function getInitialDragMultiplier() : float{ return 0.08; }
	protected function getInitialGravity() : float{ return 0.03; }

	public function canSaveWithChunk() : bool{
		return false;
	}

	/** @internal */
	public function launch() : bool{
		return $this->launched = $this->spawnWithLaunchEvent();
	}

	/** @internal */
	public function isUsableBy(Player $player) : bool{
		return !$this->closed && !$this->isFlaggedForDespawn() &&
			$player->isAlive() && $player->isConnected() && !$player->isSpectator() &&
			$this->getOwningEntityId() === $player->getId() &&
			$this->getWorld() === $player->getWorld() &&
			$this->location->distanceSquared($player->getPosition()) <= 32 ** 2 &&
			$this->hand->getInventory($player)->getItemInHand() instanceof FishingRod;
	}

	public function hasMovementUpdate() : bool{
		return $this->getTargetEntityId() === null && parent::hasMovementUpdate();
	}

	public function canCollideWith(Entity $entity) : bool{
		return !$this->floating && $this->getTargetEntityId() === null &&
			$entity instanceof Living && $entity->isAlive() && !$this->isProjectileOwner($entity) &&
			(!$entity instanceof Player || (!$entity->isSpectator() && $this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP))) &&
			parent::canCollideWith($entity);
	}

	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		if(!$entityHit->isClosed() && $entityHit->isAlive()){
			$this->setTargetEntity($entityHit);
		}
	}

	private static function getWaterSurface(Water $block) : float{
		return $block->getPosition()->y + 1 - $block->getFluidHeightPercent();
	}

	protected function calculateInterceptWithBlock(Block $block, Vector3 $start, Vector3 $end) : ?RayTraceResult{
		if($block instanceof Water && !$this->floating){
			$position = $block->getPosition();
			$bounds = new AxisAlignedBB(
				$position->x, $position->y, $position->z,
				$position->x + 1, self::getWaterSurface($block), $position->z + 1
			);
			return $bounds->calculateIntercept($start, $end);
		}
		return parent::calculateInterceptWithBlock($block, $start, $end);
	}

	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		if($blockHit instanceof Water){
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
		// Avoid reconnecting to a new session through Projectile::getOwningEntity().
		$ownerId = $this->getOwningEntityId();
		$owner = $ownerId !== null ? $this->server->getWorldManager()->findEntity($ownerId) : null;
		if(!$owner instanceof Player || !$this->isUsableBy($owner)){
			$this->flagForDespawn();
			return false;
		}

		if($this->getTargetEntityId() !== null){
			$target = $this->getTargetEntity();
			if($target === null || !$target->isAlive() || $target->getWorld() !== $this->getWorld()){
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
		$water = $world->getBlock($this->location);
		if(!$water instanceof Water){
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
		if($world->getBlockAt($this->location->getFloorX(), $this->location->getFloorY() + 1, $this->location->getFloorZ()) instanceof Water){
			$surface = $this->location->y + 0.2;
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
				$this->biteTicks = 10;
				$this->broadcastHookEvent(ActorEvent::FISH_HOOK_HOOK);
			}elseif(($this->approachTicks & 3) === 0){
				$this->showApproachParticles($surface);
			}
		}elseif($this->waitTicks === null){
			$this->waitTicks = self::rollWaitTicks($this->random, $this->lureLevel);
		}elseif($this->waitTicks > 0){
			$this->tickWait($this->waitTicks, $tickDiff);
		}
	}

	private function showApproachParticles(float $surface) : void{
		$distance = $this->approachTicks / 20;
		$wakePosition = new Vector3(
			$this->location->x + cos($this->approachAngle) * $distance,
			$surface,
			$this->location->z + sin($this->approachAngle) * $distance
		);
		$world = $this->getWorld();
		if($world->getBlock($wakePosition->subtract(0, 0.1, 0)) instanceof Water){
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

	private function tickWait(int $remaining, int $tickDiff) : void{
		$world = $this->getWorld();
		$highestBlock = $world->getHighestBlockAt($this->location->getFloorX(), $this->location->getFloorZ());
		$countdown = $tickDiff;
		if($highestBlock !== null && $highestBlock > $this->location->getFloorY()){
			if($this->random->nextBoolean()){
				$countdown -= $tickDiff;
			}
		}elseif($world->isRainingAt($this->location) && $this->random->nextRange(1, 4) === 1){
			$countdown += $tickDiff;
		}
		$this->waitTicks = $remaining - $countdown;
		if($this->waitTicks <= 0){
			$this->approachTicks = $this->random->nextRange(20, 80);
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
		if($this->biteTicks > 0 && $world->getBlock($location) instanceof Water){
			if($this->pendingCatch === null){
				$this->pendingCatch = FishingLoot::roll($this->random, $world->getBiomeId($location->getFloorX(), $location->getFloorY(), $location->getFloorZ()), $this->luckLevel);
				$this->pendingXp = $this->random->nextRange(1, 6);
			}
			$caughtItem = clone $this->pendingCatch;
			$xp = $this->pendingXp;
			$wear = 1;
		}elseif($target !== null){
			$wear = 5;
		}

		$inventory = $this->hand->getInventory($player);
		$slot = $inventory->getHeldItemIndex();
		$rod = $inventory->getItemInHand();
		$event = new PlayerFishEvent($player, $this, $caughtItem, $xp);
		$event->call();
		if($event->isCancelled() || !$this->isUsableBy($player) || $world !== $this->getWorld() ||
			$slot !== $inventory->getHeldItemIndex() || !$inventory->getItemInHand()->equalsExact($rod)
		){
			return null;
		}

		$playerPosition = $player->getPosition();
		$towardsPlayer = $playerPosition->subtractVector($location);
		try{
			if($target !== null && !$target->isClosed() && $target->isAlive() && $target->getWorld() === $world &&
				(!$target instanceof Player || (!$target->isSpectator() && $this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP)))
			){
				$target->setMotion($target->getMotion()->addVector($towardsPlayer->multiply(0.1)));
			}
			$item = $event->getCaughtItem();
			if($item !== null && !$item->isNull()){
				$world->dropItem($location, $item, $towardsPlayer->multiply(0.1)->add(0, sqrt($towardsPlayer->length()) * 0.08, 0), 0);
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
