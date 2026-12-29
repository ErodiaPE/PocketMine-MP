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

namespace pocketmine\block;

use pocketmine\block\tile\Dispenser as TileDispenser;
use pocketmine\block\utils\AnyFacing;
use pocketmine\block\utils\AnyFacingTrait;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\block\utils\FacingTowardsPlayerTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Human;
use pocketmine\entity\Living;
use pocketmine\entity\Location;
use pocketmine\entity\object\PrimedTNT;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\Egg as EggEntity;
use pocketmine\entity\projectile\IceBall as IceBallEntity;
use pocketmine\entity\projectile\Snowball as SnowballEntity;
use pocketmine\entity\projectile\SplashPotion as SplashPotionEntity;
use pocketmine\event\block\BlockDispenseEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\item\Armor;
use pocketmine\item\Arrow;
use pocketmine\item\Bucket;
use pocketmine\item\Egg;
use pocketmine\item\EntityBucket;
use pocketmine\item\Fertilizer;
use pocketmine\item\IceBall;
use pocketmine\item\Item;
use pocketmine\item\ItemBlock;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\LiquidBucket;
use pocketmine\item\PowderSnowBucket;
use pocketmine\item\Snowball;
use pocketmine\item\SplashPotion;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\Dimension;
use pocketmine\world\format\Chunk;
use pocketmine\world\Position;
use pocketmine\world\sound\CauldronEmptyPowderSnowSound;
use pocketmine\world\sound\CauldronFillPowderSnowSound;
use pocketmine\world\sound\FizzSound;
use pocketmine\world\sound\IgniteSound;
use function array_rand;
use function min;

class Dispenser extends Opaque implements AnyFacing{
	use AnyFacingTrait;
	use FacingTowardsPlayerTrait;

	protected bool $triggered = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->facing($this->facing);
		$w->bool($this->triggered);
	}

	public function isTriggered() : bool{ return $this->triggered; }

	/** @return $this */
	public function setTriggered(bool $triggered) : self{
		$this->triggered = $triggered;
		return $this;
	}

	public function onRedstoneUpdate(int $power) : void{
		$powered = $power > 0;
		if($this->triggered === $powered){
			return;
		}

		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if($powered && $tile instanceof TileDispenser){
			$tile->queueRedstonePulse(4);
		}
		$world->setBlock($this->position, $this->setTriggered($powered));
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileDispenser || $tile->isDispensing()){
			return;
		}

		for($pulses = $tile->takeDueRedstonePulses($world->getServer()->getTick()); $pulses > 0 && !$tile->isClosed(); --$pulses){
			$result = $this->dispenseOne($tile, null);
			if($result === null && !$tile->isClosed()){
				$tile->queueRedstonePulse(1, $pulses);
			}
			if($result !== true){
				break;
			}
		}
	}

	/** @return bool|null Null defers the pulse while its source or destination is locked. */
	private function dispenseOne(TileDispenser $tile, ?Player $player) : ?bool{
		$destination = $this->position->getSide($this->facing);
		$isDispenser = $this->getTypeId() === BlockTypeIds::DISPENSER;
		if($isDispenser && $this->isDispenseLocked($destination)){
			return null;
		}
		if(!BlockItemOutput::isAvailable($destination) || !$tile->beginDispense()){
			return false;
		}

		try{
			$inventory = $tile->getInventory();
			$contents = $inventory->getContents();
			if($contents === []){
				return false;
			}

			$slot = array_rand($contents);
			$stack = $contents[$slot];
			$item = (clone $stack)->setCount(1);
			if($isDispenser && BlockDispenseEvent::hasHandlers()){
				$event = new BlockDispenseEvent(clone $this, $item, $destination, $player);
				$event->call();
				if($event->isCancelled() || $tile->isClosed() || !$this->hasCurrentFacing() ||
					!$inventory->getItem($slot)->equalsExact($stack)
				){
					return true;
				}
				if($this->isDispenseLocked($destination)){
					return null;
				}
				if(!BlockItemOutput::isAvailable($destination)){
					return true;
				}
			}

			// Reserve the item before any action can call plugins or alter another inventory.
			$inventory->setItem($slot, $stack->setCount($stack->getCount() - 1));
			$result = false;
			$locked = $isDispenser && !$tile->isClosed() && $this->isDispenseLocked($destination);
			if(!$tile->isClosed() && BlockItemOutput::isAvailable($destination) &&
				!$locked && (!$isDispenser || $this->hasCurrentFacing())
			){
				$result = $isDispenser ? $this->dispenseSpecialItem($item, $destination) : null;
				$result ??= $this->dispense($item);
			}
			if($result === false || $result instanceof Item){
				$this->returnDispensedItem($tile, $slot, $result === false ? $item : $result, $result !== false);
			}
			return $locked ? null : true;
		}finally{
			$tile->endDispense();
		}
	}

	private function hasCurrentFacing() : bool{
		$block = $this->position->getWorld()->getBlock($this->position);
		return $block instanceof self && $block->getTypeId() === $this->getTypeId() && $block->facing === $this->facing;
	}

	private function isDispenseLocked(Position $destination) : bool{
		return $this->isPositionLocked($this->position) || $this->isPositionLocked($destination);
	}

	private function isPositionLocked(Position $position) : bool{
		return $position->getWorld()->isChunkLocked($position->getFloorX() >> Chunk::COORD_BIT_SIZE, $position->getFloorZ() >> Chunk::COORD_BIT_SIZE);
	}

	private function returnDispensedItem(TileDispenser $tile, int $slot, Item $item, bool $isByproduct) : void{
		$inventory = $tile->getInventory();
		if(!$tile->isClosed()){
			$current = $inventory->getItem($slot);
			if($current->isNull() || ($current->canStackWith($item) &&
				$current->getCount() < min($inventory->getMaxStackSize(), $item->getMaxStackSize()))
			){
				$inventory->setItem($slot, $item->setCount($current->getCount() + 1));
				return;
			}
			if($inventory->addItem($item) === []){
				return;
			}
		}

		if(!$isByproduct || !BlockItemOutput::eject($this->position, $this->facing, $item)){
			BlockItemOutput::dropAtSource($this->position, $item);
		}
	}

	/**
	 * Null selects normal ejection. False restores the original item and an Item returns a byproduct.
	 */
	private function dispenseSpecialItem(Item $item, Position $destination) : bool|Item|null{
		$world = $destination->getWorld();
		if($item instanceof Fertilizer){
			$target = $world->getBlock($destination);
			if(!self::canFertilize($target)){
				return false;
			}
			$fertilizer = clone $item;
			$target->onInteract($fertilizer, Facing::opposite($this->facing), new Vector3(0.5, 0.5, 0.5));
			return $fertilizer->isNull();
		}
		if($item instanceof EntityBucket && !$item->hasNamedTag() && ($water = $item->getWaterBucket()) !== null){
			return $this->dispenseBucket($water, $destination);
		}
		if($item instanceof LiquidBucket || $item instanceof Bucket || $item instanceof PowderSnowBucket){
			return $item->hasNamedTag() ? null : $this->dispenseBucket($item, $destination);
		}
		if($item instanceof ItemBlock && !$item->hasNamedTag() && ($block = $item->getBlock()) instanceof TNT){
			$tnt = new PrimedTNT(Location::fromObject($destination->add(0.5, 0, 0.5), $world));
			$tnt->setWorksUnderwater($block->worksUnderwater());
			$tnt->spawnToAll();
			$tnt->broadcastSound(new IgniteSound());
			return true;
		}
		$armorSlot = match(true){
			$item instanceof Armor => $item->getArmorSlot(),
			$item instanceof ItemBlock && ($item->getBlock() instanceof MobHead || $item->getBlock() instanceof CarvedPumpkin) => ArmorInventory::SLOT_HEAD,
			default => null
		};
		$shield = $item->getTypeId() === ItemTypeIds::SHIELD;
		if($armorSlot !== null || $shield){
			return $this->equipItem($item, $destination, $armorSlot) ? true : null;
		}
		return null;
	}

	// Calling onInteract on arbitrary blocks could open doors, press buttons or harvest berries.
	private static function canFertilize(Block $target) : bool{
		return match(true){
			$target instanceof CaveVines => !$target->hasBerries(),
			$target instanceof SweetBerryBush => $target->getAge() < SweetBerryBush::STAGE_MATURE,
			$target instanceof Azalea, $target instanceof Bamboo, $target instanceof BambooSapling,
			$target instanceof BaseBigDripleaf, $target instanceof Bush, $target instanceof CocoaBlock,
			$target instanceof Crops, $target instanceof Dirt, $target instanceof DoublePitcherCrop,
			$target instanceof FireflyBush, $target instanceof FlowerPatch, $target instanceof GlowLichen,
			$target instanceof Grass, $target instanceof Kelp, $target instanceof Leaves,
			$target instanceof MangrovePropagule, $target instanceof MossBlock, $target instanceof NetherFungus,
			$target instanceof Netherrack, $target instanceof NetherVines, $target instanceof Nylium,
			$target instanceof PaleHangingMoss, $target instanceof PitcherCrop, $target instanceof Sapling,
			$target instanceof Seagrass, $target instanceof ShelfMushroom, $target instanceof ShortDryGrass,
			$target instanceof SmallDripleaf, $target instanceof Sugarcane, $target instanceof TallDryGrass,
			$target instanceof TallGrass, $target instanceof TorchflowerCrop => true,
			default => false
		};
	}

	private function dispenseBucket(LiquidBucket|Bucket|PowderSnowBucket $item, Position $destination) : Item|false|null{
		$world = $destination->getWorld();
		$target = $world->getBlock($destination);
		$soundPosition = $destination->add(0.5, 0.5, 0.5);
		if($target->canBeWaterlogged()){
			$x = $destination->getFloorX();
			$y = $destination->getFloorY();
			$z = $destination->getFloorZ();
			$water = $target->getWater();
			if($item instanceof Bucket && $water !== null && $water->isSource()){
				if(!$world->setWaterloggingAt($x, $y, $z, null)){
					return false;
				}
				$world->addSound($soundPosition, $water->getBucketFillSound());
				return VanillaItems::WATER_BUCKET();
			}
			if($item instanceof LiquidBucket && ($liquid = $item->getLiquid()) instanceof Water && $water?->isSource() !== true){
				if($world->getDimension() === Dimension::NETHER){
					$world->addSound($soundPosition, new FizzSound());
				}elseif($world->setWaterloggingAt($x, $y, $z, $liquid->setStill(false))){
					$world->addSound($soundPosition, $liquid->getBucketEmptySound());
				}else{
					return false;
				}
				return VanillaItems::BUCKET();
			}
			return null;
		}
		if($item instanceof Bucket){
			if($target instanceof PowderSnow){
				$world->setBlock($destination, VanillaBlocks::AIR());
				$world->addSound($soundPosition, new CauldronEmptyPowderSnowSound());
				return VanillaItems::POWDER_SNOW_BUCKET();
			}
			$liquid = $target instanceof BubbleColumn ? VanillaBlocks::WATER() : $target;
			if(!$liquid instanceof Liquid || !$liquid->isSource()){
				return null;
			}
			$result = match($liquid->getTypeId()){
				BlockTypeIds::WATER => VanillaItems::WATER_BUCKET(),
				BlockTypeIds::LAVA => VanillaItems::LAVA_BUCKET(),
				default => null
			};
			if($result === null){
				return null;
			}
			$world->setBlock($destination, VanillaBlocks::AIR());
			$world->addSound($soundPosition, $liquid->getBucketFillSound());
			return $result;
		}

		if(!$target->canBeReplaced()){
			return null;
		}
		if($item instanceof PowderSnowBucket){
			$world->setBlock($destination, VanillaBlocks::POWDER_SNOW());
			$world->addSound($soundPosition, new CauldronFillPowderSnowSound());
			return VanillaItems::BUCKET();
		}
		$liquid = $item->getLiquid();
		if($liquid instanceof Water && $world->getDimension() === Dimension::NETHER){
			$world->addSound($soundPosition, new FizzSound());
		}else{
			$world->setBlock($destination, $liquid->getFlowingForm());
			$world->addSound($soundPosition, $liquid->getBucketEmptySound());
		}
		return VanillaItems::BUCKET();
	}

	private function equipItem(Item $item, Position $destination, ?int $armorSlot) : bool{
		$world = $destination->getWorld();
		$slot = $armorSlot ?? 0;
		$target = AxisAlignedBB::one()->offset($destination->x, $destination->y, $destination->z);
		foreach($world->getNearbyEntities($target) as $entity){
			if(!$entity instanceof Living || $entity->isClosed() || !$entity->isAlive() || $entity->isFlaggedForDespawn() ||
				($entity instanceof Player && $entity->isSpectator())
			){
				continue;
			}
			$inventory = $armorSlot !== null ? $entity->getArmorInventory() :
				($entity instanceof Human ? $entity->getOffHandInventory() : null);
			if($inventory === null || !$inventory->isSlotEmpty($slot)){
				continue;
			}
			foreach($inventory->getSlotValidators() as $validator){
				if($validator->validate($inventory, $item, $slot) !== null){
					continue 2;
				}
			}
			if(!$entity->isClosed() && $entity->isAlive() && !$entity->isFlaggedForDespawn() &&
				$entity->getWorld() === $world && $entity->getBoundingBox()->intersectsWith($target) && $inventory->isSlotEmpty($slot)
			){
				$inventory->setItem($slot, $item);
				return true;
			}
		}
		return false;
	}

	protected function dispense(Item $item) : bool{
		$createProjectile = match(true){
			$item instanceof Arrow && !$item->hasNamedTag() => static function(Location $location) use ($item) : ArrowEntity{
				$projectile = new ArrowEntity($location, null, false);
				$projectile->setPickupItem($item);
				return $projectile;
			},
			$item instanceof Snowball => static fn(Location $location) => new SnowballEntity($location, null),
			$item instanceof IceBall => static fn(Location $location) => new IceBallEntity($location, null),
			$item instanceof Egg => static fn(Location $location) => new EggEntity($location, null),
			$item instanceof SplashPotion && !$item->hasNamedTag() => static function(Location $location) use ($item) : SplashPotionEntity{
				$projectile = new SplashPotionEntity($location, null, $item->getType());
				$projectile->setLinger($item->willLinger());
				return $projectile;
			},
			default => null
		};
		if($createProjectile === null){
			return BlockItemOutput::eject($this->position, $this->facing, $item);
		}
		if(!$this->position->isValid()){
			return false;
		}
		$destination = $this->position->getSide($this->facing);
		if(!BlockItemOutput::isAvailable($destination)){
			return false;
		}

		[$x, $y, $z] = Facing::OFFSET[$this->facing];
		$direction = new Vector3($x, $y, $z);
		[$yaw, $pitch] = match($this->facing){
			Facing::DOWN => [0, 90],
			Facing::UP => [0, -90],
			Facing::NORTH => [180, 0],
			Facing::SOUTH => [0, 0],
			Facing::WEST => [90, 0],
			Facing::EAST => [270, 0],
			default => throw new \LogicException("Invalid dispenser facing")
		};
		$location = Location::fromObject(
			$this->position->add(0.5, 0.5, 0.5)->addVector($direction->multiply(0.75)),
			$this->position->getWorld(),
			$yaw,
			$pitch
		);
		$projectile = $createProjectile($location);
		$projectile->setMotion($direction->multiply(match(true){
			$projectile instanceof ArrowEntity => 1.1,
			$projectile instanceof SplashPotionEntity => 1.375,
			default => 1.5
		}));

		if(!$projectile->callLaunchEvent() || !$projectile->isAlive() ||
			!BlockItemOutput::isAvailable($destination) || !BlockItemOutput::isAvailable($projectile->getPosition())
		){
			$projectile->close();
			return false;
		}
		$projectile->spawnToAll();
		return true;
	}

	public function onNearbyBlockChange() : void{
		$this->onRedstoneUpdate(RedstonePower::getInput($this));
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($player !== null){
			$this->facing = $this->getFacingTowardsPlayer($blockReplace, $player);
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($player !== null){
			$tile = $this->position->getWorld()->getTile($this->position);
			if($tile instanceof TileDispenser && $tile->canOpenWith($item->getCustomName())){
				if($this->getTypeId() === BlockTypeIds::DISPENSER && $item->isNull() && $player->isSneakPressed()){
					$this->dispenseOne($tile, $player);
				}else{
					$player->setCurrentWindow($tile->getInventory());
				}
			}
		}
		return true;
	}
}
