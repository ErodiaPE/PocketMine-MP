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

use pocketmine\block\tile\DecoratedPot as TileDecoratedPot;
use pocketmine\block\utils\FacesOppositePlacingPlayerTrait;
use pocketmine\block\utils\HorizontalFacing;
use pocketmine\block\utils\SupportType;
use pocketmine\data\bedrock\item\ItemTypeDeserializeException;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\entity\projectile\Projectile;
use pocketmine\item\Item;
use pocketmine\item\TieredTool;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\player\Player;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use pocketmine\world\GameRule;
use function array_map;
use function count;
use function str_ends_with;

class DecoratedPot extends Transparent implements HorizontalFacing, Waterloggable{
	use FacesOppositePlacingPlayerTrait;

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(1 / 16, 0, 1 / 16)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::CENTER;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		$tile = $this->position->getWorld()->getTile($this->position);
		if($tile instanceof TileDecoratedPot){
			$tile->insertOne($item);
		}
		return true;
	}

	public function onProjectileHit(Projectile $projectile, RayTraceResult $hitResult) : void{
		if(!$this->position->getWorld()->isGameRuleEnabled(GameRule::PROJECTILES_CAN_BREAK_BLOCKS)){
			return;
		}
		$owner = $projectile->getOwningEntity();
		if($owner === null && $projectile->getOwningEntityId() !== null){
			return; //the shooter is gone, so we can't check whether they were allowed to break this
		}
		//any tool shatters the pot into its sherds, as a projectile does
		$tool = VanillaItems::WOODEN_SWORD();
		$this->position->getWorld()->useBreakOn($this->position, $tool, $owner instanceof Player ? $owner : null, createParticles: true);
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	public function getSilkTouchDrops(Item $item) : array{
		return [$this->getPotItem()];
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		if(!$item instanceof TieredTool){
			return [$this->getPotItem()];
		}
		$tile = $this->position->getWorld()->getTile($this->position);
		if(!$tile instanceof TileDecoratedPot || !$this->isDecorated($tile)){
			return [VanillaItems::BRICK()->setCount(4)];
		}

		$sherds = $tile->getSherds();
		//Keep the whole pot if any face uses an unknown decoration, e.g. from a newer world.
		if(count($sherds) !== 4){
			return [$this->getPotItem()];
		}
		$drops = [];
		foreach($sherds as $sherd){
			if($sherd !== TileDecoratedPot::PLAIN_SHERD && !str_ends_with($sherd, "_pottery_sherd")){
				return [$this->getPotItem()];
			}
			try{
				$drops[] = GlobalItemDataHandlers::getDeserializer()->deserializeType(new SavedItemData($sherd));
			}catch(ItemTypeDeserializeException){
				return [$this->getPotItem()];
			}
		}
		return $drops;
	}

	private function isDecorated(TileDecoratedPot $tile) : bool{
		foreach($tile->getSherds() as $sherd){
			if($sherd !== TileDecoratedPot::PLAIN_SHERD){
				return true;
			}
		}
		return false;
	}

	/** The pot with its decoration, but never its contents (those are dropped separately) */
	private function getPotItem() : Item{
		$result = $this->asItem();
		$tile = $this->position->getWorld()->getTile($this->position);
		if($tile instanceof TileDecoratedPot && $this->isDecorated($tile)){
			$result->setCustomBlockData(CompoundTag::create()->setTag(TileDecoratedPot::TAG_SHERDS, new ListTag(
				array_map(fn(string $sherd) => new StringTag($sherd), $tile->getSherds()),
				NBT::TAG_String
			)));
		}
		return $result;
	}
}
