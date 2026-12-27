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

use pocketmine\block\tile\BrushableBlock as TileBrushableBlock;
use pocketmine\block\utils\BlockEventHelper;
use pocketmine\block\utils\Fallable;
use pocketmine\block\utils\FallableTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\object\FallingBlock;
use pocketmine\event\block\BlockFormEvent;
use pocketmine\item\Durable;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\sound\BlockBreakSound;
use function max;

class SuspiciousSand extends Opaque implements Fallable{
	use FallableTrait;

	public const MAX_BRUSHED_PROGRESS = 3;

	private const REQUIRED_BRUSHES = 10;
	/** Number of brushes needed to reach each stage */
	private const STAGE_BRUSH_COUNTS = [0, 1, 3, 6];
	private const BRUSH_COOLDOWN_TICKS = 10;
	private const RESET_DELAY_TICKS = 40;
	private const DECAY_INTERVAL_TICKS = 4;
	private const DECAY_CHECK_TICKS = 2;

	private int $brushedProgress = 0;
	private bool $hanging = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(0, self::MAX_BRUSHED_PROGRESS, $this->brushedProgress);
		$w->bool($this->hanging);
	}

	public function getBrushedProgress() : int{ return $this->brushedProgress; }

	/** @return $this */
	public function setBrushedProgress(int $brushedProgress) : self{
		if($brushedProgress < 0 || $brushedProgress > self::MAX_BRUSHED_PROGRESS){
			throw new \InvalidArgumentException("Brushed progress must be in range 0 ... " . self::MAX_BRUSHED_PROGRESS);
		}
		$this->brushedProgress = $brushedProgress;
		return $this;
	}

	public function isHanging() : bool{ return $this->hanging; }

	/** @return $this */
	public function setHanging(bool $hanging) : self{
		$this->hanging = $hanging;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->hanging = true;
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	protected function getBrushedResult() : Block{
		return VanillaBlocks::SAND();
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item->getTypeId() !== ItemTypeIds::BRUSH || $player?->isAdventure(true) === true){
			return false;
		}
		if($this->brush($face) && $item instanceof Durable && ($player === null || $player->hasFiniteResources())){
			$item->applyDamage(1);
		}
		return true;
	}

	/**
	 * Brushes the block once. Brushing too soon after the previous time does nothing.
	 * Returns true if this completed the brushing, turning the block into the plain one and dropping its content.
	 */
	public function brush(int $face = Facing::UP) : bool{
		$world = $this->position->getWorld();
		if($world->getBlock($this->position)->getStateId() !== $this->getStateId()){
			return false;
		}
		$tile = $this->getOrCreateTile();
		$tick = $world->getServer()->getTick();
		if($tile->isCompletingBrush() || $tick < $tile->getNextBrushTick()){
			return false;
		}
		$tile->setNextBrushTick($tick + self::BRUSH_COOLDOWN_TICKS);
		$tile->setResetTick($tick + self::RESET_DELAY_TICKS);

		$count = $this->getBrushCount($tile) + 1;
		if($count < self::REQUIRED_BRUSHES){
			if($this->applyBrushCount($tile, $count)){
				$world->scheduleDelayedBlockUpdate($this->position, self::DECAY_CHECK_TICKS);
			}
			return false;
		}

		$tile->setCompletingBrush(true);
		try{
			$content = $tile->resolveHiddenItem();
			if($content === null){
				return false;
			}
			$result = $this->getBrushedResult();
			if(BlockFormEvent::hasHandlers()){
				$event = new BlockFormEvent($this, $result, $this);
				$event->call();
				if($event->isCancelled() || $world->getTile($this->position) !== $tile ||
					$world->getBlock($this->position)->getStateId() !== $this->getStateId()){
					return false;
				}
				$result = $event->getNewState();
				// A plugin may edit the contents while handling the event.
				$content = $tile->resolveHiddenItem();
				if($content === null){
					return false;
				}
			}
			$world->setBlock($this->position, $result);
			if($world->getBlock($this->position) instanceof self){
				return false;
			}
			if(!$content->isNull()){
				$world->dropItem($this->position->getSide($face)->add(0.5, 0.5, 0.5), $content);
			}
			return true;
		}finally{
			$tile->setCompletingBrush(false);
		}
	}

	public function ticksRandomly() : bool{
		return $this->brushedProgress > 0;
	}

	/** Scheduled updates aren't saved, so this resumes the decay after a chunk reload. */
	public function onRandomTick() : void{
		$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, self::DECAY_CHECK_TICKS);
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $this->getOrCreateTile();
		$count = $this->getBrushCount($tile);
		if($count === 0){
			return;
		}
		$tick = $world->getServer()->getTick();
		if($tick >= $tile->getResetTick()){
			$count = max(0, $count - 2);
			if(!$this->applyBrushCount($tile, $count)){
				return;
			}
			$tile->setResetTick($tick + self::DECAY_INTERVAL_TICKS);
		}
		if($count > 0){
			$world->scheduleDelayedBlockUpdate($this->position, self::DECAY_CHECK_TICKS);
		}
	}

	private function getOrCreateTile() : TileBrushableBlock{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TileBrushableBlock){
			$tile = new TileBrushableBlock($world, $this->position->asVector3());
			$world->addTile($tile);
		}
		return $tile;
	}

	/** The count isn't saved: after a reload it is restored from the visible stage. */
	private function getBrushCount(TileBrushableBlock $tile) : int{
		$count = $tile->getBrushCount();
		return $count > 0 ? $count : self::STAGE_BRUSH_COUNTS[$this->brushedProgress];
	}

	/** Returns false if the change of stage was cancelled. */
	private function applyBrushCount(TileBrushableBlock $tile, int $count) : bool{
		$stage = self::MAX_BRUSHED_PROGRESS;
		while(self::STAGE_BRUSH_COUNTS[$stage] > $count){
			$stage--;
		}
		if($stage !== $this->brushedProgress && !BlockEventHelper::form($this, (clone $this)->setBrushedProgress($stage), $this)){
			return false;
		}
		$tile->setBrushCount($count);
		return true;
	}

	/** Suspicious blocks break when they fall. */
	public function onHitGround(FallingBlock $blockEntity) : bool{
		$blockEntity->getWorld()->addSound($blockEntity->getPosition(), new BlockBreakSound($this));
		return false;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}
}
