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

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\DripstoneThickness;
use pocketmine\block\utils\Fallable;
use pocketmine\block\utils\FallableTrait;
use pocketmine\block\utils\SupportType;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\object\FallingBlock;
use pocketmine\item\Item;
use pocketmine\math\Axis;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\sound\BlockBreakSound;
use function mt_rand;

/**
 * Stalactites (hanging) and stalagmites. Also the base of the other spike blocks.
 * TODO: the random horizontal model offset is not implemented
 */
class PointedDripstone extends Transparent implements Fallable, Waterloggable{
	use FallableTrait {
		onNearbyBlockChange as private startFalling;
	}

	private const MAX_STALACTITE_LENGTH = 7;
	private const MAX_STALAGMITE_SEARCH = 10;
	private const MAX_DRIPPING_STALACTITE_LENGTH = 10;
	private const MAX_CAULDRON_SEARCH = 10;

	protected DripstoneThickness $thickness = DripstoneThickness::TIP;
	protected bool $hanging = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->enum($this->thickness);
		$w->bool($this->hanging);
	}

	public function getThickness() : DripstoneThickness{ return $this->thickness; }

	/** @return $this */
	public function setThickness(DripstoneThickness $thickness) : self{
		$this->thickness = $thickness;
		return $this;
	}

	public function isHanging() : bool{ return $this->hanging; }

	/** @return $this */
	public function setHanging(bool $hanging) : self{
		$this->hanging = $hanging;
		return $this;
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	protected function recalculateCollisionBoxes() : array{
		$inset = match($this->thickness){
			DripstoneThickness::TIP, DripstoneThickness::MERGE => 5 / 16,
			DripstoneThickness::FRUSTUM => 4 / 16,
			DripstoneThickness::MIDDLE => 3 / 16,
			DripstoneThickness::BASE => 2 / 16
		};
		$box = AxisAlignedBB::one()->squash(Axis::X, $inset)->squash(Axis::Z, $inset);
		if($this->thickness === DripstoneThickness::TIP){
			$box->trim($this->hanging ? Facing::DOWN : Facing::UP, 5 / 16);
		}
		return [$box];
	}

	private function isSameSpike(Block $block, bool $hanging) : bool{
		return $block instanceof PointedDripstone && $block->hasSameTypeId($this) && $block->hanging === $hanging;
	}

	private function canBeSupportedAt(Block $at, bool $hanging) : bool{
		$face = $hanging ? Facing::UP : Facing::DOWN;
		return $this->isSameSpike($at->getSide($face), $hanging) || $at->getAdjacentSupportType($face)->hasCenterSupport();
	}

	/**
	 * Returns the thickness this spike should have if it were located at the position of $at.
	 */
	public function calculateThickness(Block $at) : DripstoneThickness{
		$growth = $this->hanging ? Facing::DOWN : Facing::UP;
		$next = $at->getSide($growth);
		if($this->isSameSpike($next, !$this->hanging)){
			return DripstoneThickness::MERGE;
		}
		if(!$next instanceof PointedDripstone || !$this->isSameSpike($next, $this->hanging)){
			return DripstoneThickness::TIP;
		}
		if($next->thickness === DripstoneThickness::TIP || $next->thickness === DripstoneThickness::MERGE){
			return DripstoneThickness::FRUSTUM;
		}
		return $this->isSameSpike($at->getSide(Facing::opposite($growth)), $this->hanging) ? DripstoneThickness::MIDDLE : DripstoneThickness::BASE;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$hanging = $face === Facing::DOWN || ($face !== Facing::UP && $clickVector->y > 0.5);
		if(!$this->canBeSupportedAt($blockReplace, $hanging)){
			$hanging = !$hanging;
			if(!$this->canBeSupportedAt($blockReplace, $hanging)){
				return false;
			}
		}
		$this->hanging = $hanging;
		$this->thickness = $this->calculateThickness($blockReplace);
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onNearbyBlockChange() : void{
		$world = $this->position->getWorld();
		if(!$this->canBeSupportedAt($this, $this->hanging)){
			if($this->hanging && $this->getSide(Facing::DOWN)->canBeReplaced()){
				$this->startFalling();
			}else{
				$world->useBreakOn($this->position);
			}
			return;
		}
		$thickness = $this->calculateThickness($this);
		if($thickness !== $this->thickness){
			$this->thickness = $thickness;
			$world->setBlock($this->position, $this);
		}
	}

	/** Falling spikes shatter into an item instead of being placed again. */
	public function onHitGround(FallingBlock $blockEntity) : bool{
		$world = $blockEntity->getWorld();
		$world->dropItem($blockEntity->getPosition(), $this->asItem());
		$world->addSound($blockEntity->getPosition(), new BlockBreakSound($this));
		return false;
	}

	//shortcut: vanilla scales damage with the length of the fallen column, only the tip hurts here with a fixed value
	public function getFallDamagePerBlock() : float{
		return $this->thickness === DripstoneThickness::TIP || $this->thickness === DripstoneThickness::MERGE ? 6.0 : 0.0;
	}

	public function getMaxFallDamage() : float{
		return 40.0;
	}

	public function onEntityLand(Entity $entity) : ?float{
		if(!$this->hanging && $this->thickness === DripstoneThickness::TIP){
			//fall damage is (distance - 3): this yields the vanilla (distance + 2 - 3) * 2
			$entity->setFallDistance($entity->getFallDistance() * 2 + 1);
		}
		return null;
	}

	/** Whether this spike type grows from a water-soaked dripstone block. */
	protected function canGrow() : bool{
		return true;
	}

	public function ticksRandomly() : bool{
		return $this->hanging && $this->canGrow();
	}

	public function onRandomTick() : void{
		if(!$this->ticksRandomly()){
			return;
		}
		$dripRoll = mt_rand(0, 255);
		$tryGrowing = mt_rand(0, 87) === 0;
		if($dripRoll >= 45 && !$tryGrowing){
			return;
		}

		$root = $this->getSide(Facing::UP);
		if(!$root->getSupportType(Facing::DOWN)->hasCenterSupport() || $this->isSameSpike($root, true)){
			return;
		}
		$above = $root->getSide(Facing::UP);
		$source = $above instanceof Lava ? $above : $above->getWater();
		if($source === null || !$source->isSource()){
			return;
		}

		if($dripRoll < ($source instanceof Water ? 45 : 15)){
			$this->dripIntoCauldron($source);
		}
		if($tryGrowing && $root instanceof DripstoneBlock && $source instanceof Water){
			$this->growColumn(mt_rand(0, 1) === 0);
		}
	}

	private function dripIntoCauldron(Water|Lava $source) : void{
		$tip = $this->findStalactiteTip(self::MAX_DRIPPING_STALACTITE_LENGTH);
		if($tip === null){
			return;
		}
		for($distance = 1; $distance <= self::MAX_CAULDRON_SEARCH; ++$distance){
			$target = $tip->getSide(Facing::DOWN, $distance);
			if($target->getTypeId() === BlockTypeIds::AIR){
				continue;
			}

			$filled = null;
			if($target instanceof Cauldron){
				$filled = $source instanceof Water ?
					VanillaBlocks::WATER_CAULDRON()->setFillLevel(1) :
					VanillaBlocks::LAVA_CAULDRON()->setFillLevel(FillableCauldron::MAX_FILL_LEVEL);
			}elseif($source instanceof Water && $target instanceof WaterCauldron &&
				$target->getFillLevel() < FillableCauldron::MAX_FILL_LEVEL && $target->getCustomWaterColor() === null
			){
				$filled = (clone $target)->setFillLevel($target->getFillLevel() + 1);
			}

			if($filled !== null && BlockEventHelper::form($target, $filled, $tip)){
				$position = $target->getPosition();
				$position->getWorld()->addSound($position->add(0.5, 0.5, 0.5), $filled->getFillSound());
			}
			return;
		}
	}

	/**
	 * Grows the stalactite rooted at this block, or the stalagmite below it.
	 */
	public function growColumn(bool $stalactite) : void{
		$tip = $this->findStalactiteTip(self::MAX_STALACTITE_LENGTH);
		if($tip === null){
			return;
		}

		if($stalactite){
			if($this->position->getFloorY() - $tip->position->getFloorY() < self::MAX_STALACTITE_LENGTH - 1){
				$this->growInto($tip->getSide(Facing::DOWN), true);
			}
			return;
		}

		for($i = 1; $i <= self::MAX_STALAGMITE_SEARCH; ++$i){
			$block = $tip->getSide(Facing::DOWN, $i);
			if($block->getTypeId() === BlockTypeIds::AIR){
				continue;
			}
			if($i > 1 && (
				($block instanceof PointedDripstone && $this->isSameSpike($block, false) && $block->thickness === DripstoneThickness::TIP) ||
				$block->getSupportType(Facing::UP)->hasCenterSupport()
			)){
				$this->growInto($tip->getSide(Facing::DOWN, $i - 1), false);
			}
			return;
		}
	}

	private function findStalactiteTip(int $maxLength) : ?self{
		$tip = $this;
		for($length = 1; $length < $maxLength && $tip->thickness !== DripstoneThickness::TIP; ++$length){
			$next = $tip->getSide(Facing::DOWN);
			if(!$next instanceof self || !$this->isSameSpike($next, true)){
				return null;
			}
			$tip = $next;
		}
		return $tip->thickness === DripstoneThickness::TIP ? $tip : null;
	}

	private function growInto(Block $target, bool $hanging) : void{
		$pos = $target->getPosition();
		if($target->getTypeId() === BlockTypeIds::AIR && $pos->getWorld()->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())){
			$spike = clone $this;
			BlockEventHelper::grow($target, $spike->setHanging($hanging)->setThickness(DripstoneThickness::TIP), null);
		}
	}
}
