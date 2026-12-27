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

namespace pocketmine\crafting;

use pocketmine\block\BlockTypeIds;
use pocketmine\block\Planks;
use pocketmine\item\Armor;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\AvailableEnchantmentRegistry;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\Rarity;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\TieredTool;
use pocketmine\item\ToolTier;
use pocketmine\item\VanillaArmorMaterials;
use pocketmine\nbt\tag\IntTag;
use function intdiv;
use function max;
use function mb_check_encoding;
use function mb_strlen;
use function min;
use function preg_match;
use function trim;

final class AnvilRecipe{
	private const TAG_REPAIR_COST = "RepairCost";

	private function __construct(
		public readonly Item $result,
		public readonly int $levelCost,
		public readonly int $materialCount
	){}

	private static function priorWork(Item $item) : int{
		$tag = $item->getNamedTag()->getTag(self::TAG_REPAIR_COST);
		return $tag instanceof IntTag ? max(0, $tag->getValue()) : 0;
	}

	private static function isRepairMaterial(Durable $input, Item $material) : bool{
		$id = $material->getTypeId();
		if($input instanceof TieredTool){
			return match($input->getTier()){
				ToolTier::WOOD => $material->getBlock() instanceof Planks,
				ToolTier::STONE => match($material->getBlock()->getTypeId()){
					BlockTypeIds::COBBLESTONE, BlockTypeIds::BLACKSTONE, BlockTypeIds::COBBLED_DEEPSLATE => true,
					default => false
				},
				ToolTier::COPPER => $id === ItemTypeIds::COPPER_INGOT,
				ToolTier::IRON => $id === ItemTypeIds::IRON_INGOT,
				ToolTier::GOLD => $id === ItemTypeIds::GOLD_INGOT,
				ToolTier::DIAMOND => $id === ItemTypeIds::DIAMOND,
				ToolTier::NETHERITE => $id === ItemTypeIds::NETHERITE_INGOT
			};
		}
		if($input instanceof Armor){
			return match($input->getMaterial()){
				VanillaArmorMaterials::LEATHER() => $id === ItemTypeIds::LEATHER,
				VanillaArmorMaterials::CHAINMAIL(), VanillaArmorMaterials::IRON() => $id === ItemTypeIds::IRON_INGOT,
				VanillaArmorMaterials::COPPER() => $id === ItemTypeIds::COPPER_INGOT,
				VanillaArmorMaterials::GOLD() => $id === ItemTypeIds::GOLD_INGOT,
				VanillaArmorMaterials::DIAMOND() => $id === ItemTypeIds::DIAMOND,
				VanillaArmorMaterials::NETHERITE() => $id === ItemTypeIds::NETHERITE_INGOT,
				VanillaArmorMaterials::TURTLE() => $id === ItemTypeIds::SCUTE,
				default => false
			};
		}
		return match($input->getTypeId()){
			ItemTypeIds::ELYTRA => $id === ItemTypeIds::PHANTOM_MEMBRANE,
			ItemTypeIds::MACE => $id === ItemTypeIds::BREEZE_ROD,
			ItemTypeIds::SHIELD => $material->getBlock() instanceof Planks,
			default => false
		};
	}

	private static function mergeEnchantments(Item $result, Item $material, bool $book) : int{
		$registry = AvailableEnchantmentRegistry::getInstance();
		$cost = 0;
		foreach($material->getEnchantments() as $enchantment){
			$type = $enchantment->getType();
			if($result->getTypeId() !== ItemTypeIds::ENCHANTED_BOOK && !$registry->isAvailableForItem($type, $result)){
				continue;
			}
			foreach($result->getEnchantments() as $present){
				if($present->getType() !== $type && !$type->isCompatibleWith($present->getType())){
					continue 2;
				}
			}
			$old = $result->getEnchantmentLevel($type);
			$incoming = $enchantment->getLevel();
			$new = min($type->getMaxLevel(), $old === $incoming ? $old + 1 : $incoming);
			if($new <= $old){
				continue;
			}
			$multiplier = match(true){
				$type === VanillaEnchantments::IMPALING() => 2, //Bedrock charges half of what its rarity suggests
				$type->getRarity() === Rarity::UNCOMMON => 2,
				$type->getRarity() === Rarity::RARE => 4,
				$type->getRarity() === Rarity::MYTHIC => 8,
				default => 1
			};
			// Bedrock charges only for the levels gained by the target.
			$cost += ($new - $old) * ($book ? max(1, intdiv($multiplier, 2)) : $multiplier);
			$result->addEnchantment(new EnchantmentInstance($type, $new));
		}
		return $cost;
	}

	/** A null name keeps the old name. An empty name clears it. */
	public static function calculate(Item $input, Item $material, ?string $name) : ?self{
		if($input->isNull()){
			return null;
		}
		$result = clone $input;
		$cost = 0;
		$used = 0;
		$prior = self::priorWork($input);
		if($name !== null && $name !== $input->getCustomName()){
			if(!mb_check_encoding($name, "UTF-8") || mb_strlen($name, "UTF-8") > 30 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0){
				return null;
			}
			if(trim($name) === ""){
				$name = "";
			}
			if($name !== $input->getCustomName()){
				$result->setCustomName($name);
				$cost = 1;
			}
		}
		$renameCost = $cost;
		if(!$material->isNull()){
			if($input->getCount() !== 1){
				return null;
			}
			$book = $material->getTypeId() === ItemTypeIds::ENCHANTED_BOOK;
			if($book && $input->getTypeId() === ItemTypeIds::BOOK){
				//plain books accept every enchantment, but only from an enchanting table
				return null;
			}
			if($result instanceof Durable && self::isRepairMaterial($result, $material)){
				$unit = max(1, intdiv($result->getMaxDurability(), 4));
				$used = min($material->getCount(), intdiv($result->getDamage() + $unit - 1, $unit));
				$result->setDamage(max(0, $result->getDamage() - $unit * $used));
				if($used === 0){
					return null;
				}
				$cost += $used;
			}else{
				if(!$book){
					if(!$result instanceof Durable || !$material instanceof Durable || $result->getStateId() !== $material->getStateId()){
						return null;
					}
					if($result->getDamage() > 0){
						$max = $result->getMaxDurability();
						$result->setDamage(max(0, $result->getDamage() + $material->getDamage() - $max - intdiv($max * 12, 100)));
						$cost += 2;
					}
				}
				$cost += self::mergeEnchantments($result, $material, $book);
				$used = 1;
			}
			if($cost === $renameCost){
				// Two identical, undamaged tools can still be combined when changing the name.
				if($renameCost === 0 || $book || $material->hasEnchantments()){
					return null;
				}
			}else{
				$otherPrior = self::priorWork($material);
				$cost += $otherPrior;
				$result->getNamedTag()->setInt(self::TAG_REPAIR_COST, min(0x7fffffff, 2 * max($prior, $otherPrior) + 1));
			}
		}
		return $cost === 0 ? null : new self($result, $prior + $cost, $used);
	}
}
