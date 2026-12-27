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
use pocketmine\block\utils\SculkVibration;
use pocketmine\block\WoodenButton;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\object\EndCrystal;
use pocketmine\event\entity\EntityCombustByEntityEvent;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\ProjectileHitBlockEvent;
use pocketmine\event\entity\ProjectileHitEntityEvent;
use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\player\Player;
use pocketmine\ServerProperties;
use pocketmine\timings\Timings;
use function atan2;
use function ceil;
use function count;
use function sqrt;
use function strlen;
use function usort;
use const M_PI;
use const PHP_INT_MAX;

abstract class Projectile extends Entity{
	private const TAG_STUCK_ON_BLOCK_POS = "StuckToBlockPos";
	private const TAG_DAMAGE = "damage"; //TAG_Double
	private const TAG_OWNER_PLAYER_UUID = "OwnerPlayerUUID"; //TAG_ByteArray
	private const TAG_TILE_X = "tileX"; //TAG_Int
	private const TAG_TILE_Y = "tileY"; //TAG_Int
	private const TAG_TILE_Z = "tileZ"; //TAG_Int

	protected float $damage = 0.0;
	protected ?Vector3 $blockHit = null;
	private ?string $ownerPlayerUUID = null;

	public function __construct(Location $location, ?Entity $shootingEntity, ?CompoundTag $nbt = null){
		parent::__construct($location, $nbt);
		if($shootingEntity !== null){
			$this->setOwningEntity($shootingEntity);
		}
	}

	public function setOwningEntity(?Entity $owner) : void{
		parent::setOwningEntity($owner);
		// Keep player attribution for the PvP check even if the shooter logs out before impact.
		$this->ownerPlayerUUID = $owner instanceof Player ? $owner->getUniqueId()->getBytes() : null;
	}

	private function resolvePlayerOwner() : ?Player{
		// Don't reconnect throwable effects such as ender pearl teleports to a new session.
		if($this->ownerPlayerUUID === null || $this instanceof Throwable){
			return null;
		}
		$player = $this->server->getPlayerByRawUUID($this->ownerPlayerUUID);
		if($player !== null){
			parent::setOwningEntity($player);
		}
		return $player;
	}

	public function getOwningEntity() : ?Entity{
		// A chunk can load before its shooter logs back in.
		return parent::getOwningEntity() ?? $this->resolvePlayerOwner();
	}

	protected function isProjectileOwner(Entity $entity) : bool{
		return $entity->getId() === $this->getOwningEntityId() ||
			($this->ownerPlayerUUID !== null && $entity instanceof Player && $entity->getUniqueId()->getBytes() === $this->ownerPlayerUUID);
	}

	protected function hasProjectileOwner() : bool{
		return $this->getOwningEntityId() !== null || $this->ownerPlayerUUID !== null;
	}

	private function isRemoved() : bool{
		return $this->closed || $this->isFlaggedForDespawn();
	}

	/**
	 * @internal Used by items to launch a projectile before consuming resources.
	 */
	public function spawnWithLaunchEvent() : bool{
		if(!$this->callLaunchEvent()){
			return false;
		}
		$this->spawnToAll();
		return true;
	}

	/** @internal Use when the ammunition must be rechecked before spawning. */
	public function callLaunchEvent() : bool{
		$event = new ProjectileLaunchEvent($this);
		$event->call();
		if($this->isRemoved()){
			return false;
		}
		if($event->isCancelled()){
			$this->flagForDespawn();
			return false;
		}
		return true;
	}

	public function attack(EntityDamageEvent $source) : void{
		if($source->getCause() === EntityDamageEvent::CAUSE_VOID){
			parent::attack($source);
		}
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->setMaxHealth(1);
		$this->setHealth(1);
		$this->damage = $nbt->getDouble(self::TAG_DAMAGE, $this->damage);
		$ownerUUID = $nbt->getByteArray(self::TAG_OWNER_PLAYER_UUID, "");
		if(strlen($ownerUUID) === 16){
			$this->ownerPlayerUUID = $ownerUUID;
			$this->resolvePlayerOwner();
		}

		if(($stuckOnBlockPosTag = $nbt->getListTag(self::TAG_STUCK_ON_BLOCK_POS, IntTag::class)) !== null){
			if(count($stuckOnBlockPosTag) !== 3){
				throw new SavedDataLoadingException(self::TAG_STUCK_ON_BLOCK_POS . " tag should be a list of 3 TAG_Int");
			}

			$values = $stuckOnBlockPosTag->getValue();

			$this->blockHit = new Vector3($values[0]->getValue(), $values[1]->getValue(), $values[2]->getValue());
		}elseif(($tileXTag = $nbt->getTag(self::TAG_TILE_X)) instanceof IntTag && ($tileYTag = $nbt->getTag(self::TAG_TILE_Y)) instanceof IntTag && ($tileZTag = $nbt->getTag(self::TAG_TILE_Z)) instanceof IntTag){
			$this->blockHit = new Vector3($tileXTag->getValue(), $tileYTag->getValue(), $tileZTag->getValue());
		}
	}

	public function canCollideWith(Entity $entity) : bool{
		return ($entity instanceof Living || $entity instanceof EndCrystal) && !$this->onGround;
	}

	public function canBeCollidedWith() : bool{
		return false;
	}

	/**
	 * Returns the base damage applied on collision. This is multiplied by the projectile's speed to give a result
	 * damage.
	 */
	public function getBaseDamage() : float{
		return $this->damage;
	}

	/**
	 * Sets the base amount of damage applied by the projectile.
	 */
	public function setBaseDamage(float $damage) : void{
		$this->damage = $damage;
	}

	/**
	 * Returns the amount of damage this projectile will deal to the entity it hits.
	 */
	public function getResultDamage() : int{
		return (int) ceil($this->damage);
	}

	protected function getInitialKnockbackForce() : float{
		return Living::DEFAULT_KNOCKBACK_FORCE;
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();

		$nbt->setDouble(self::TAG_DAMAGE, $this->damage);
		if($this->ownerPlayerUUID !== null){
			$nbt->setByteArray(self::TAG_OWNER_PLAYER_UUID, $this->ownerPlayerUUID);
		}

		if($this->blockHit !== null){
			$nbt->setTag(self::TAG_STUCK_ON_BLOCK_POS, new ListTag([
				new IntTag($this->blockHit->getFloorX()),
				new IntTag($this->blockHit->getFloorY()),
				new IntTag($this->blockHit->getFloorZ())
			]));
		}

		return $nbt;
	}

	protected function applyDragBeforeGravity() : bool{
		return true;
	}

	public function onNearbyBlockChange() : void{
		if($this->blockHit !== null && $this->getWorld()->isInLoadedTerrain($this->blockHit)){
			$blockHit = $this->getWorld()->getBlock($this->blockHit);
			if(!$blockHit->collidesWithBB($this->getBoundingBox()->expandedCopy(0.001, 0.001, 0.001))){
				$this->blockHit = null;
			}
		}

		parent::onNearbyBlockChange();
	}

	public function hasMovementUpdate() : bool{
		return $this->blockHit === null && parent::hasMovementUpdate();
	}

	/** @return iterable<Entity> */
	protected function getCollisionCandidates(AxisAlignedBB $area) : iterable{
		return $this->getWorld()->getCollidingEntities($area, $this);
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$this->blocksAround = null;

		Timings::$projectileMove->startTiming();
		Timings::$projectileMoveRayTrace->startTiming();

		$start = $this->location->asVector3();
		$end = $start->add($dx, $dy, $dz);

		$hitResult = null;
		$buttons = [];

		$world = $this->getWorld();
		foreach(VoxelRayTrace::betweenPoints($start, $end) as $vector3){
			$block = $world->getBlockAt($vector3->x, $vector3->y, $vector3->z);
			if($this instanceof Arrow && $block instanceof WoodenButton && !$block->isPressed()){
				$buttons[] = $block->getPosition();
			}

			$blockHitResult = $this->calculateInterceptWithBlock($block, $start, $end);
			if($blockHitResult !== null){
				$end = $blockHitResult->hitVector;
				$hitResult = [$block, $blockHitResult];
				break;
			}
		}

		$entityDistance = PHP_INT_MAX;
		$canPierceEntities = $this->canContinueAfterEntityHit();
		$hits = [];

		$newDiff = $end->subtractVector($start);
		foreach($this->getCollisionCandidates($this->boundingBox->addCoord($newDiff->x, $newDiff->y, $newDiff->z)->expand(1, 1, 1)) as $entity){
			if($this->ticksLived < 5 && $this->isProjectileOwner($entity)){
				continue;
			}

			$entityBB = $entity->boundingBox->expandedCopy(0.3, 0.3, 0.3);
			$entityHitResult = $entityBB->calculateIntercept($start, $end);

			if($entityHitResult === null){
				continue;
			}

			$distance = $this->location->distanceSquared($entityHitResult->hitVector);

			if($canPierceEntities){
				$hits[] = [$entity, $entityHitResult, $distance];
			}elseif($distance < $entityDistance){
				$entityDistance = $distance;
				$hitResult = [$entity, $entityHitResult];
				$end = $entityHitResult->hitVector;
			}
		}

		if($canPierceEntities){
			usort($hits, static fn(array $a, array $b) : int => $a[2] <=> $b[2]);
		}
		Timings::$projectileMoveRayTrace->stopTiming();

		if($hitResult !== null){
			$hits[] = [$hitResult[0], $hitResult[1], 0];
		}

		$stoppedAtHit = false;
		foreach($hits as [$objectHit, $rayTraceResult]){
			if($canPierceEntities && $objectHit instanceof Entity && ($objectHit->isClosed() || !$objectHit->isAlive())){
				// An earlier hit during this movement may have removed another target.
				continue;
			}
			$this->location = Location::fromObject($rayTraceResult->hitVector, $world, $this->location->yaw, $this->location->pitch);
			$this->recalculateBoundingBox();

			if($objectHit instanceof Entity){
				$ev = new ProjectileHitEntityEvent($this, $rayTraceResult, $objectHit);
				$specificHitFunc = fn() => $this->onHitEntity($objectHit, $rayTraceResult);
			}else{
				$ev = new ProjectileHitBlockEvent($this, $rayTraceResult, $objectHit);
				$specificHitFunc = fn() => $this->onHitBlock($objectHit, $rayTraceResult);
			}

			$motionBeforeOnHit = clone $this->motion;
			$ev->call();
			if(!$this->isRemoved()){
				$this->onHit($ev);
			}
			if(!$this->isRemoved()){
				$specificHitFunc();
			}
			if($this->closed){
				Timings::$projectileMove->stopTiming();
				return;
			}

			$keptMotion = $motionBeforeOnHit->equals($this->motion);
			if($objectHit instanceof Entity && !$this->isRemoved() && $keptMotion && $this->canContinueAfterEntityHit() &&
				$this->getWorld() === $world && $this->location->equals($rayTraceResult->hitVector)
			){
				continue;
			}

			$end = $rayTraceResult->hitVector;
			$stoppedAtHit = true;
			$this->isCollided = $this->onGround = true;
			if($keptMotion){
				$this->motion = Vector3::zero();
			}
			break;
		}
		if(!$stoppedAtHit){
			$this->location = Location::fromObject($end, $world, $this->location->yaw, $this->location->pitch);
			$this->recalculateBoundingBox();
			$this->isCollided = $this->onGround = false;
			$this->blockHit = null;

			//recompute angles...
			$f = sqrt(($this->motion->x ** 2) + ($this->motion->z ** 2));
			$this->setRotation(
				atan2($this->motion->x, $this->motion->z) * 180 / M_PI,
				atan2($this->motion->y, $f) * 180 / M_PI
			);
		}

		// A piercing arrow can stop before the block hit found during the ray trace.
		foreach($buttons as $position){
			$button = $world->getBlock($position);
			if($button instanceof WoodenButton){
				$button->onArrowPassed($start, $end);
			}
		}

		$world->onEntityMoved($this);
		$this->checkBlockIntersections();

		Timings::$projectileMove->stopTiming();
	}

	/**
	 * Whether this projectile can keep flying after hitting an entity. Checked before tracing and after each hit.
	 */
	protected function canContinueAfterEntityHit() : bool{
		return false;
	}

	/**
	 * Called by move() when raytracing blocks to discover whether the block should be considered as a point of impact.
	 * This can be overridden by other projectiles to allow altering the blocks which are collided with (for example
	 * some projectiles collide with any non-air block).
	 *
	 * @return RayTraceResult|null the result of the ray trace if successful, or null if no interception is found.
	 */
	protected function calculateInterceptWithBlock(Block $block, Vector3 $start, Vector3 $end) : ?RayTraceResult{
		return $block->calculateIntercept($start, $end);
	}

	/**
	 * Called when the projectile hits something. Override this to perform non-target-specific effects when the
	 * projectile hits something.
	 */
	protected function onHit(ProjectileHitEvent $event) : void{

	}

	/**
	 * Called when the projectile collides with an Entity.
	 */
	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		$damage = $this->getResultDamage();

		if($damage >= 0 && !$entityHit->isClosed() && $entityHit->isAlive()){
			$owner = $this->getOwningEntity();
			if($owner === null){
				$ev = new EntityDamageByEntityEvent($this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, $damage);
			}else{
				$ev = new EntityDamageByChildEntityEvent($owner, $this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, $damage);
			}

			$weaponEnchantmentDamage = $this->getWeaponEnchantmentDamage($entityHit);
			if($weaponEnchantmentDamage !== 0.0){
				$ev->setModifier($weaponEnchantmentDamage, EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS);
			}
			$ev->setKnockBack($this->getInitialKnockbackForce());
			if($this->isPlayerDamageBlocked($entityHit, $owner)){
				$ev->cancel();
			}
			$entityHit->attack($ev);

			if(!$ev->isCancelled() && !$ev->isBlockedByShield() && $this->isOnFire() && !$this->isRemoved() && !$entityHit->isClosed()){
				$combust = new EntityCombustByEntityEvent($this, $entityHit, 5);
				$combust->call();
				if(!$combust->isCancelled() && !$this->isRemoved() && !$entityHit->isClosed()){
					$entityHit->setOnFire($combust->getDuration());
				}
			}
			if(!$ev->isCancelled() && !$ev->isBlockedByShield() && !$this->isRemoved() && !$entityHit->isClosed()){
				$this->onDamageEntity($entityHit);
			}
		}

		if(!$this->isRemoved() && $this->despawnsOnEntityHit()){
			$this->flagForDespawn();
		}
	}

	protected function isPlayerDamageBlocked(Entity $target, ?Entity $owner) : bool{
		$shooterUUID = $owner instanceof Player ? $owner->getUniqueId()->getBytes() : $this->ownerPlayerUUID;
		return $target instanceof Player &&
			$shooterUUID !== null &&
			$shooterUUID !== $target->getUniqueId()->getBytes() &&
			!$this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP);
	}

	protected function getWeaponEnchantmentDamage(Entity $target) : float{
		return 0.0;
	}

	protected function onDamageEntity(Entity $target) : void{
	}

	/**
	 * Called when the projectile collides with a Block.
	 */
	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		$this->blockHit = $blockHit->getPosition()->asVector3();
		$blockHit->onProjectileHit($this, $hitResult);
		SculkVibration::emit($hitResult->getHitVector(), 2, $this);
	}

	/**
	 * @deprecated This will be dropped in favor of deciding whether to despawn within `onHitEntity()` method.
	 */
	protected function despawnsOnEntityHit() : bool{
		return true;
	}
}
