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

use pocketmine\block\Air;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BubbleColumn;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\data\bedrock\BoatTypeIdMap;
use pocketmine\entity\utils\BoatMovement;
use pocketmine\event\entity\EntityBlockChangeEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Boat as BoatItem;
use pocketmine\item\BoatType;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use pocketmine\world\GameRule;
use function abs;
use function array_search;
use function array_splice;
use function cos;
use function count;
use function deg2rad;
use function floor;
use function fmod;
use function min;
use function sin;
use function spl_object_id;

class Boat extends Entity{
	public const WIDTH = 1.4;
	public const HEIGHT = 0.455;
	/** Bedrock reports the hull anchor, while Entity uses the bottom of the collision box. */
	public const NETWORK_OFFSET = 0.375;
	/** Bedrock places the player's feet slightly below the configured seat position. */
	private const RIDER_FEET_OFFSET = -0.025;
	private const TAG_VARIANT = "Variant"; // TAG_Int
	private const TAG_ITEM_DATA = "PMMP_BoatItemData"; // TAG_Compound

	/** @var list<Player> */
	private array $passengers = [];
	private ?BoatMovement $controls = null;
	private ?CompoundTag $itemData = null;
	private bool $resting = false;
	private bool $ejecting = false;

	public function __construct(Location $location, ?CompoundTag $nbt = null, private BoatType $boatType = BoatType::OAK){
		parent::__construct($location, $nbt);
	}

	public static function getNetworkTypeId() : string{ return EntityIds::BOAT; }

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(self::HEIGHT, self::WIDTH);
	}

	protected function getInitialGravity() : float{ return 0.04; }

	protected function getInitialDragMultiplier() : float{ return 0.02; }

	public function getOffsetPosition(Vector3 $vector3) : Vector3{
		return $vector3->add(0, self::NETWORK_OFFSET, 0);
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$variant = $nbt->getTag(self::TAG_VARIANT);
		if($variant instanceof IntTag){
			$this->boatType = BoatTypeIdMap::getInstance()->fromId($variant->getValue()) ?? BoatType::OAK;
		}
		$itemData = $nbt->getTag(self::TAG_ITEM_DATA);
		$this->itemData = $itemData instanceof CompoundTag ? clone $itemData : null;
		$this->setMaxHealth(4);
		$this->setHealth(4);
		$this->networkPropertiesDirty = true;
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT()->setInt(self::TAG_VARIANT, BoatTypeIdMap::getInstance()->toId($this->boatType));
		if($this->itemData !== null){
			$nbt->setTag(self::TAG_ITEM_DATA, clone $this->itemData);
		}
		return $nbt;
	}

	public function canSaveWithChunk() : bool{
		return $this->isAlive() && !$this->isFlaggedForDespawn() && parent::canSaveWithChunk();
	}

	public function getBoatType() : BoatType{ return $this->boatType; }

	public function getPickedItem() : BoatItem{
		return $this->getBoatItem();
	}

	/** @internal Remembers the custom name, lore and other data of the item used to place this boat. */
	public function setItemData(BoatItem $item) : void{
		$data = $item->getNamedTag();
		$this->itemData = $data->getCount() > 0 ? clone $data : null;
		$this->setNameTag($item->getCustomName());
	}

	public function getBoatItem() : BoatItem{
		$item = $this->boatType->asItem($this instanceof ChestBoat);
		if($this->itemData !== null){
			$item->setNamedTag(clone $this->itemData);
		}
		return $item->setCustomName($this->getNameTag());
	}

	/** @return list<Player> */
	public function getPassengers() : array{ return $this->passengers; }

	public function getDriver() : ?Player{ return $this->passengers[0] ?? null; }

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if($this->ejecting || $this->isClosed() || $this->isFlaggedForDespawn() || !$this->isAlive() ||
			count($this->passengers) >= ($this instanceof ChestBoat ? 1 : 2) ||
			!$player->isConnected() || !$player->isAlive() || $player->isSpectator() || $player->isSleeping() ||
			$player->getVehicle() !== null || $player->getWorld() !== $this->getWorld() ||
			!$player->canInteract($this->location, Player::MAX_REACH_DISTANCE_ENTITY_INTERACTION)){
			return false;
		}

		$this->passengers[] = $player;
		if($this->getDriver() === $player){
			$this->controls = new BoatMovement();
			$this->setNoClientPredictions(false);
		}
		$this->refreshSeats();
		$this->broadcastLink($player, $this->getDriver() === $player ? EntityLink::TYPE_RIDER : EntityLink::TYPE_PASSENGER, causedByRider: true);
		$this->scheduleUpdate();
		return true;
	}

	private function seatOffset(int $index) : Vector3{
		$x = $index === 1 ? -0.6 : ($this instanceof ChestBoat || count($this->passengers) === 2 ? 0.2 : 0.0);
		return new Vector3($x, $this->boatType === BoatType::BAMBOO ? 0.1 : -0.2, 0);
	}

	private function refreshSeats() : void{
		foreach($this->passengers as $index => $rider){
			$rider->setVehicle($this, $this->seatOffset($index));
		}
		$this->movePassengers();
	}

	private function movePassengers() : void{
		$angle = deg2rad($this->location->yaw);
		foreach($this->passengers as $index => $rider){
			$offset = $this->seatOffset($index);
			$rider->moveWithVehicle($this->location->add(cos($angle) * $offset->x, $offset->y + self::RIDER_FEET_OFFSET, sin($angle) * $offset->x));
		}
	}

	public function removePassenger(Player $player, bool $reposition = true, bool $causedByRider = false) : void{
		$index = array_search($player, $this->passengers, true);
		if($index === false){
			return;
		}

		array_splice($this->passengers, $index, 1);
		if($index === 0){
			$this->controls = $this->passengers === [] ? null : new BoatMovement();
			$this->getNetworkProperties()->setFloat(EntityMetadataProperties::PADDLE_TIME_LEFT, 0.0);
			$this->getNetworkProperties()->setFloat(EntityMetadataProperties::PADDLE_TIME_RIGHT, 0.0);
		}
		$player->setVehicle(null);
		$this->broadcastLink($player, EntityLink::TYPE_REMOVE, $causedByRider);
		if($reposition && $player->isConnected() && $player->isAlive() && $this->location->isValid() && $player->getWorld() === $this->getWorld()){
			$exit = $this->findExit($player);
			$player->moveWithVehicle($exit);
			$player->getNetworkSession()->syncMovement($exit, mode: MovePlayerPacket::MODE_RESET);
		}
		if(!$this->ejecting && ($driver = $this->getDriver()) !== null){
			$this->refreshSeats();
			if($index === 0){
				$this->broadcastLink($driver, EntityLink::TYPE_RIDER);
			}
		}
	}

	private function findExit(Player $player) : Vector3{
		$world = $this->getWorld();
		$radius = $player->getSize()->getWidth() / 2;
		$height = $player->getSize()->getHeight();
		$top = $this->location->add(0, self::HEIGHT, 0);
		foreach([[0, 0], [1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dz]){
			$pos = $top->add($dx * 1.2, 0, $dz * 1.2);
			$box = new AxisAlignedBB($pos->x - $radius, $pos->y, $pos->z - $radius, $pos->x + $radius, $pos->y + $height, $pos->z + $radius);
			if($this->hasLoadedFootprint($box) && $world->getBlockCollisionBoxes($box) === []){
				return $pos;
			}
		}
		return $player->getPosition();
	}

	private function ejectPassengers(bool $reposition) : void{
		$this->ejecting = true;
		foreach($this->passengers as $rider){
			$this->removePassenger($rider, $reposition);
		}
		$this->ejecting = false;
	}

	private function makeLink(Player $rider, int $type, bool $immediate, bool $causedByRider) : SetActorLinkPacket{
		return SetActorLinkPacket::create(new EntityLink(
			$this->id, $rider->getId(), $type, $immediate, $causedByRider, $this->controls?->getAngularVelocity() ?? 0.0
		));
	}

	private function broadcastLink(Player $rider, int $type, bool $causedByRider = false) : void{
		$packet = $this->makeLink($rider, $type, immediate: false, causedByRider: $causedByRider);
		$targets = $this->hasSpawned + [spl_object_id($rider) => $rider];
		foreach($targets as $viewer){
			if($viewer->isConnected() && ($viewer === $rider || isset($rider->getViewers()[spl_object_id($viewer)]))){
				$viewer->getNetworkSession()->sendDataPacket($packet);
			}
		}
	}

	/** @internal The two actors may spawn in either order for a new observer. */
	public function sendPassengerLink(Player $viewer, Player $rider) : void{
		$key = spl_object_id($viewer);
		if(isset($this->hasSpawned[$key]) && ($viewer === $rider || isset($rider->getViewers()[$key]))){
			$type = $rider === $this->getDriver() ? EntityLink::TYPE_RIDER : EntityLink::TYPE_PASSENGER;
			$viewer->getNetworkSession()->sendDataPacket($this->makeLink($rider, $type, immediate: true, causedByRider: false));
		}
	}

	protected function getMovementViewers() : array{
		$viewers = parent::getMovementViewers();
		// Absolute position updates would reset the driver's prediction history every tick.
		if($this->controls?->isPredicting() === true && ($driver = $this->getDriver()) !== null){
			unset($viewers[spl_object_id($driver)]);
		}
		return $viewers;
	}

	protected function sendSpawnPacket(Player $player) : void{
		parent::sendSpawnPacket($player);
		foreach($this->passengers as $rider){
			$this->sendPassengerLink($player, $rider);
		}
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setInt(EntityMetadataProperties::VARIANT, BoatTypeIdMap::getInstance()->toId($this->boatType));
		$properties->setByte(EntityMetadataProperties::CONTROLLING_RIDER_SEAT_NUMBER, 0);
		if($this->controls !== null){
			$properties->setGenericFlag(EntityMetadataFlags::NO_AI, false);
		}
	}

	public function acceptInput(Player $player, PlayerAuthInputPacket $packet) : bool{
		return $player === $this->getDriver() && $player->getVehicle() === $this && $this->isAlive() &&
			!$this->isFlaggedForDespawn() && $this->controls !== null && $this->controls->acceptInput($this->id, $packet);
	}

	private function hasLoadedFootprint(AxisAlignedBB $box) : bool{
		$world = $this->getWorld();
		$minX = (int) floor($box->minX) >> Chunk::COORD_BIT_SIZE;
		$maxX = (int) floor($box->maxX) >> Chunk::COORD_BIT_SIZE;
		$minZ = (int) floor($box->minZ) >> Chunk::COORD_BIT_SIZE;
		$maxZ = (int) floor($box->maxZ) >> Chunk::COORD_BIT_SIZE;
		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				if(!$world->isChunkLoaded($x, $z) || $world->isChunkLocked($x, $z)){
					return false;
				}
			}
		}
		return true;
	}

	public function hasMovementUpdate() : bool{
		return $this->controls !== null || $this->forceMovementUpdate || $this->motion->lengthSquared() > 0.0 || (!$this->onGround && !$this->resting);
	}

	/** @internal The hull rests at the top of a source and follows the level of flowing water. */
	public static function getWaterSurface(Water $water) : float{
		return $water->getPosition()->y + 1 - $water->getFluidHeightPercent() + 1 / 9;
	}

	private function waterSurface(int $x, int $y, int $z) : ?float{
		$block = $this->getWorld()->getBlockAt($x, $y, $z);
		if($block instanceof BubbleColumn){
			return $y + 1.0;
		}
		$water = $block->getWater();
		return $water !== null ? self::getWaterSurface($water) : null;
	}

	protected function tryChangeMovement() : void{
		$this->resting = false;
		$x = $this->location->getFloorX();
		$z = $this->location->getFloorZ();
		$anchor = $this->location->y + self::NETWORK_OFFSET;
		$y = (int) floor($anchor);
		$water = $this->waterSurface($x, $y, $z);
		$world = $this->getWorld();
		$wet = $water !== null || (!$this->onGround && $world->getBlockAt($x, $y, $z) instanceof Air && $this->waterSurface($x, $y - 1, $z) !== null);
		$friction = $wet ? 0.9 : 1.0;
		if($this->onGround && !$wet){
			$ground = $world->getBlockAt($x, (int) floor($this->location->y - 0.01), $z);
			$friction = $ground instanceof Air ? 0.9 : $ground->getFrictionFactor();
		}

		if($this->controls !== null){
			$this->motion = $this->controls->steer($this->motion, $this->location->yaw, $friction, $wet || $this->onGround);
			$this->location->yaw = fmod($this->location->yaw + $this->controls->getAngularVelocity(), 360.0);
			$this->getNetworkProperties()->setFloat(EntityMetadataProperties::PADDLE_TIME_LEFT, $this->controls->getLeftPaddleTime());
			$this->getNetworkProperties()->setFloat(EntityMetadataProperties::PADDLE_TIME_RIGHT, $this->controls->getRightPaddleTime());
		}else{
			$this->motion = new Vector3($this->motion->x * $friction ** 2, $this->motion->y, $this->motion->z * $friction ** 2);
		}

		$vertical = ($this->motion->y - ($this->hasGravity() ? $this->gravity : 0.0)) * (1 - $this->drag);
		if($water !== null && $anchor < $water){
			$depth = $this->waterSurface($x, $y + 1, $z) !== null ? 1.0 : $water - $anchor;
			$vertical = min($depth * 0.135, $vertical * 0.7 + 0.05);
			$this->resetFallDistance();
		}
		if($this->controls === null && $water !== null && abs($water - $anchor) < 0.001 && $this->motion->lengthSquared() < 0.000001){
			$this->resting = true;
			$this->motion = Vector3::zero();
			return;
		}
		$this->motion = $this->motion->withComponents(null, $vertical, null);
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		// Moving a vehicle must never synchronously generate terrain.
		if(!$this->hasLoadedFootprint($this->boundingBox->addCoord($dx, 0, $dz))){
			$this->motion = new Vector3(0, $dy, 0);
			$dx = $dz = 0.0;
		}
		parent::move($dx, $dy, $dz);
		if(!$this->isClosed() && ($dx !== 0.0 || $dz !== 0.0)){
			$this->breakLilyPads();
		}
	}

	private function breakLilyPads() : void{
		// Check only the surface row, and only materialize a block when the palette contains a lily.
		$world = $this->getWorld();
		$y = (int) floor($this->boundingBox->maxY + 0.499);
		$maxX = (int) floor($this->boundingBox->maxX + 0.499);
		$maxZ = (int) floor($this->boundingBox->maxZ + 0.499);
		for($x = (int) floor($this->boundingBox->minX - 0.499); $x <= $maxX; ++$x){
			for($z = (int) floor($this->boundingBox->minZ - 0.499); $z <= $maxZ; ++$z){
				$id = $world->getBlockStateIdAt($x, $y, $z);
				if($id === null || ($id >> Block::INTERNAL_STATE_DATA_BITS) !== BlockTypeIds::LILY_PAD){
					continue;
				}
				$lily = $world->getBlockAt($x, $y, $z);
				$event = new EntityBlockChangeEvent($this, $lily, VanillaBlocks::AIR());
				$event->call();
				if($this->isClosed() || !$this->isAlive() || $this->getWorld() !== $world){
					return;
				}
				if(!$event->isCancelled() && $world->getBlockStateIdAt($x, $y, $z) === $id && $world->useBreakOn($lily->getPosition())){
					$this->motion = $this->motion->multiply(0.5);
				}
			}
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$updated = parent::entityBaseTick($tickDiff);
		if($this->passengers !== []){
			$this->movePassengers();
			$driver = $this->getDriver();
			if($driver !== null && $this->controls !== null && $driver->isConnected()){
				$correction = $this->controls->checkPrediction($this->getOffsetPosition($this->location), $this->motion, $this->location->yaw, $this->onGround);
				if($correction !== null){
					$driver->getNetworkSession()->sendDataPacket($correction);
				}
			}
		}
		return $updated;
	}

	protected function setPositionAndRotation(Vector3 $pos, float $yaw, float $pitch) : bool{
		$this->ejectPassengers(true);
		return parent::setPositionAndRotation($pos, $yaw, $pitch);
	}

	public function setHealth(float $amount) : void{
		// A newly placed boat may be hit before its first tick. It still has to release its cargo.
		if($amount <= 0 && $this->justCreated && $this->isAlive()){
			$this->kill();
			return;
		}
		parent::setHealth($amount);
	}

	public function attack(EntityDamageEvent $source) : void{
		if(!$this->isAlive() || $this->isClosed() || $this->isFlaggedForDespawn()){
			return;
		}
		if($source instanceof EntityDamageByEntityEvent && ($damager = $source->getDamager()) instanceof Player && $damager->isCreative()){
			$source->setBaseDamage($this->getMaxHealth());
		}
		parent::attack($source);
	}

	protected function onDeath() : void{
		$this->ejectPassengers(true);
		$damage = $this->getLastDamageCause();
		if($damage instanceof EntityDamageByEntityEvent && ($damager = $damage->getDamager()) instanceof Player && $damager->isCreative()){
			return;
		}
		if($damage?->getCause() !== EntityDamageEvent::CAUSE_VOID && $this->getWorld()->isGameRuleEnabled(GameRule::DO_ENTITY_DROPS)){
			$this->getWorld()->dropItem($this->location, $this->getBoatItem());
		}
	}

	protected function onDispose() : void{
		$this->ejectPassengers(false);
		parent::onDispose();
	}
}
