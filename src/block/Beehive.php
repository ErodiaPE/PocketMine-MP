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

use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\GlassBottle;
use pocketmine\item\Item;
use pocketmine\item\Shears;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function max;
use function min;

/**
 * There are no bees yet, so honey only comes from worlds or plugins which set the honey level.
 */
class Beehive extends Opaque implements HorizontalFacing{
	use FacesOppositePlacingPlayerTrait{
		place as private placeFacing;
		describeBlockOnlyState as private describeFacing;
	}

	public const MAX_HONEY_LEVEL = 5;

	private const TAG_HONEY_LEVEL = "HoneyLevel"; //TAG_Byte, only on silk touched items

	private int $honeyLevel = 0;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$this->describeFacing($w);
		$w->boundedIntAuto(0, self::MAX_HONEY_LEVEL, $this->honeyLevel);
	}

	public function getHoneyLevel() : int{ return $this->honeyLevel; }

	/** @return $this */
	public function setHoneyLevel(int $honeyLevel) : self{
		if($honeyLevel < 0 || $honeyLevel > self::MAX_HONEY_LEVEL){
			throw new \InvalidArgumentException("Honey level must be in range 0-" . self::MAX_HONEY_LEVEL);
		}
		$this->honeyLevel = $honeyLevel;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$tag = $item->getCustomBlockData()?->getTag(self::TAG_HONEY_LEVEL);
		if($tag instanceof ByteTag){
			$this->honeyLevel = max(0, min(self::MAX_HONEY_LEVEL, $tag->getValue()));
		}
		return $this->placeFacing($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($this->honeyLevel < self::MAX_HONEY_LEVEL){
			return false;
		}
		$world = $this->position->getWorld();
		if($item instanceof Shears){
			$item->applyDamage(1);
			$world->dropItem($this->position->add(0.5, 0.5, 0.5)->getSide($this->facing), VanillaItems::HONEYCOMB()->setCount(3));
		}elseif($item instanceof GlassBottle){
			$item->pop();
			$returnedItems[] = VanillaItems::HONEY_BOTTLE();
		}else{
			return false;
		}
		$this->honeyLevel = 0;
		$world->setBlock($this->position, $this);
		return true;
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	public function getSilkTouchDrops(Item $item) : array{
		$result = $this->asItem();
		$data = $this->position->getWorld()->getTile($this->position)?->getCleanedNBT() ?? new CompoundTag();
		if($this->honeyLevel > 0){
			$data->setByte(self::TAG_HONEY_LEVEL, $this->honeyLevel);
		}
		if($data->getCount() > 0){
			$result->setCustomBlockData($data);
		}
		return [$result];
	}

	public function getFlameEncouragement() : int{
		return 5;
	}

	public function getFlammability() : int{
		return 20;
	}
}
