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
use pocketmine\block\utils\SaplingType;
use pocketmine\block\utils\StaticSupportTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\event\block\StructureGrowEvent;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\generator\object\BigOakTree;
use pocketmine\world\generator\object\OakTree;
use pocketmine\world\generator\object\TreeFactory;
use function mt_rand;

class Sapling extends Flowable{
	use StaticSupportTrait;

	protected bool $ready = false;

	private SaplingType $saplingType;

	public function __construct(BlockIdentifier $idInfo, string $name, BlockTypeInfo $typeInfo, SaplingType $saplingType){
		parent::__construct($idInfo, $name, $typeInfo);
		$this->saplingType = $saplingType;
	}

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->ready);
	}

	public function isReady() : bool{ return $this->ready; }

	/** @return $this */
	public function setReady(bool $ready) : self{
		$this->ready = $ready;
		return $this;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::DOWN);
		return $supportBlock->hasTypeTag(BlockTypeTags::DIRT) ||
			$supportBlock->hasTypeTag(BlockTypeTags::MUD) ||
			$supportBlock instanceof MossBlock;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if(!$item instanceof Fertilizer || !$this->canBeSupportedAt($this) || ($this->requiresSquare() && $this->findSquare() === null)){
			return false;
		}
		if(mt_rand(1, 100) > 45 || $this->advance($player, consumeIfBlocked: true)){
			$item->applyToPlant($this);

			return true;
		}

		return false;
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$world = $this->position->getWorld();
		if($this->canBeSupportedAt($this) && $world->getFullLight($this->position->up()) >= 9 && mt_rand(1, 7) === 1){
			$this->advance(null);
		}
	}

	private function requiresSquare() : bool{
		return $this->saplingType === SaplingType::DARK_OAK || $this->saplingType === SaplingType::PALE_OAK;
	}

	private function advance(?Player $player, bool $consumeIfBlocked = false) : bool{
		if($this->ready){
			return $this->grow($player, $consumeIfBlocked);
		}
		if($this->requiresSquare() && $this->findSquare() === null){
			return false;
		}
		return BlockEventHelper::grow($this, (clone $this)->setReady(true), $player);
	}

	/**
	 * Returns the north-west corner of a 2x2 square of this sapling which includes this one, if any.
	 */
	private function findSquare() : ?Vector3{
		$world = $this->position->getWorld();
		foreach([0, -1] as $offsetX){
			foreach([0, -1] as $offsetZ){
				$corner = $this->position->add($offsetX, 0, $offsetZ);
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
					if($world->getBlock($corner->add($x, 0, $z))->getTypeId() !== $this->getTypeId()){
						continue 2;
					}
				}
				return $corner;
			}
		}
		return null;
	}

	private function grow(?Player $player, bool $consumeIfBlocked) : bool{
		$square = match($this->saplingType){
			SaplingType::SPRUCE, SaplingType::JUNGLE, SaplingType::DARK_OAK, SaplingType::PALE_OAK => $this->findSquare(),
			default => null
		};
		if($square === null && $this->requiresSquare()){
			return false;
		}
		$origin = $square ?? $this->position;

		$random = new Random(mt_rand());
		$tree = TreeFactory::get($random, $this->saplingType->getTreeType(), $square !== null, fromSapling: true);
		$world = $this->position->getWorld();
		$x = $origin->getFloorX();
		$y = $origin->getFloorY();
		$z = $origin->getFloorZ();
		$transaction = $tree->getBlockTransaction($world, $x, $y, $z, $random);
		if($transaction === null && $tree instanceof OakTree){
			$transaction = (new BigOakTree())->getBlockTransaction($world, $x, $y, $z, $random);
		}
		if($transaction === null){
			return $consumeIfBlocked;
		}

		if(($this->saplingType === SaplingType::OAK || $this->saplingType === SaplingType::BIRCH) && $random->nextBoundedInt(20) === 0){
			$this->tryPlaceNest($transaction, $x, $y, $z);
		}

		$ev = new StructureGrowEvent($this, $transaction, $player);
		$ev->call();
		if(!$ev->isCancelled()){
			return $transaction->apply();
		}
		return false;
	}

	/** A nest belongs to the growth transaction so cancellation also removes it. */
	private function tryPlaceNest(BlockTransaction $transaction, int $x, int $y, int $z) : void{
		$world = $this->position->getWorld();
		$flower = false;
		for($dx = -2; $dx <= 2; ++$dx){
			for($dz = -2; $dz <= 2; ++$dz){
				$nearby = $world->getBlockAt($x + $dx, $y, $z + $dz);
				if($nearby instanceof Flower || $nearby->getTypeId() === BlockTypeIds::FLOWERING_AZALEA){
					$flower = true;
					break 2;
				}
			}
		}
		if(!$flower){
			return;
		}
		for($yy = $y + 1; $yy < $y + 32 && $transaction->fetchBlockAt($x, $yy, $z) instanceof Wood; ++$yy){
			if($transaction->fetchBlockAt($x, $yy + 1, $z + 1) instanceof Leaves &&
				$transaction->fetchBlockAt($x, $yy, $z + 1)->getTypeId() === BlockTypeIds::AIR &&
				$transaction->fetchBlockAt($x, $yy, $z + 2)->getTypeId() === BlockTypeIds::AIR){
				$transaction->addBlockAt($x, $yy, $z + 1, VanillaBlocks::BEE_NEST()->setFacing(Facing::SOUTH));
				return;
			}
		}
	}

	public function getFuelTime() : int{
		return 100;
	}
}
