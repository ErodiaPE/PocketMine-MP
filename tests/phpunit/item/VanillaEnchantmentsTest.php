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

namespace pocketmine\item;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\EnchantmentIdMap;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\item\enchantment\AvailableEnchantmentRegistry;
use pocketmine\item\enchantment\EnchantingHelper;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\StringToEnchantmentParser;
use pocketmine\item\enchantment\VanillaEnchantments as Enchantments;
use pocketmine\nbt\LittleEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\TreeRoot;
use function count;
use function in_array;

final class VanillaEnchantmentsTest extends TestCase{

	/** @return \Generator<string, array{int, int, Enchantment}, void, void> */
	private static function bedrockEnchantments() : \Generator{
		// Bedrock's Enchant::Type values. These expectations are independent of EnchantmentIds.
		yield "protection" => [0, 4, Enchantments::PROTECTION()];
		yield "fire_protection" => [1, 4, Enchantments::FIRE_PROTECTION()];
		yield "feather_falling" => [2, 4, Enchantments::FEATHER_FALLING()];
		yield "blast_protection" => [3, 4, Enchantments::BLAST_PROTECTION()];
		yield "projectile_protection" => [4, 4, Enchantments::PROJECTILE_PROTECTION()];
		yield "thorns" => [5, 3, Enchantments::THORNS()];
		yield "respiration" => [6, 3, Enchantments::RESPIRATION()];
		yield "depth_strider" => [7, 3, Enchantments::DEPTH_STRIDER()];
		yield "aqua_affinity" => [8, 1, Enchantments::AQUA_AFFINITY()];
		yield "sharpness" => [9, 5, Enchantments::SHARPNESS()];
		yield "smite" => [10, 5, Enchantments::SMITE()];
		yield "bane_of_arthropods" => [11, 5, Enchantments::BANE_OF_ARTHROPODS()];
		yield "knockback" => [12, 2, Enchantments::KNOCKBACK()];
		yield "fire_aspect" => [13, 2, Enchantments::FIRE_ASPECT()];
		yield "looting" => [14, 3, Enchantments::LOOTING()];
		yield "efficiency" => [15, 5, Enchantments::EFFICIENCY()];
		yield "silk_touch" => [16, 1, Enchantments::SILK_TOUCH()];
		yield "unbreaking" => [17, 3, Enchantments::UNBREAKING()];
		yield "fortune" => [18, 3, Enchantments::FORTUNE()];
		yield "power" => [19, 5, Enchantments::POWER()];
		yield "punch" => [20, 2, Enchantments::PUNCH()];
		yield "flame" => [21, 1, Enchantments::FLAME()];
		yield "infinity" => [22, 1, Enchantments::INFINITY()];
		yield "luck_of_the_sea" => [23, 3, Enchantments::LUCK_OF_THE_SEA()];
		yield "lure" => [24, 3, Enchantments::LURE()];
		yield "frost_walker" => [25, 2, Enchantments::FROST_WALKER()];
		yield "mending" => [26, 1, Enchantments::MENDING()];
		yield "binding" => [27, 1, Enchantments::BINDING()];
		yield "vanishing" => [28, 1, Enchantments::VANISHING()];
		yield "impaling" => [29, 5, Enchantments::IMPALING()];
		yield "riptide" => [30, 3, Enchantments::RIPTIDE()];
		yield "loyalty" => [31, 3, Enchantments::LOYALTY()];
		yield "channeling" => [32, 1, Enchantments::CHANNELING()];
		yield "multishot" => [33, 1, Enchantments::MULTISHOT()];
		yield "piercing" => [34, 4, Enchantments::PIERCING()];
		yield "quick_charge" => [35, 3, Enchantments::QUICK_CHARGE()];
		yield "soul_speed" => [36, 3, Enchantments::SOUL_SPEED()];
		yield "swift_sneak" => [37, 3, Enchantments::SWIFT_SNEAK()];
		yield "wind_burst" => [38, 3, Enchantments::WIND_BURST()];
		yield "density" => [39, 5, Enchantments::DENSITY()];
		yield "breach" => [40, 4, Enchantments::BREACH()];
		yield "lunge" => [41, 3, Enchantments::LUNGE()];
	}

	/** @return \Generator<string, array{string, int, int, Enchantment}, void, void> */
	public static function bedrockEnchantmentData() : \Generator{
		foreach(self::bedrockEnchantments() as $name => [$id, $maxLevel, $enchantment]){
			yield $name => [$name, $id, $maxLevel, $enchantment];
		}
	}

	public function testRegistryHasExactlyTheBedrockEnchantments() : void{
		self::assertCount(42, Enchantments::getAll());
		self::assertCount(42, AvailableEnchantmentRegistry::getInstance()->getAll());
		self::assertNull(EnchantmentIdMap::getInstance()->fromId(42));
		$parser = StringToEnchantmentParser::getInstance();
		self::assertNull($parser->parse("sweeping_edge"));
		self::assertSame(Enchantments::BINDING(), $parser->parse("curse of binding"));
		self::assertSame(Enchantments::VANISHING(), $parser->parse("curse of vanishing"));
	}

	#[DataProvider("bedrockEnchantmentData")]
	public function testIdLevelAndBinaryNbt(string $name, int $id, int $maxLevel, Enchantment $enchantment) : void{
		$map = EnchantmentIdMap::getInstance();
		self::assertSame($id, $map->toId($enchantment));
		self::assertSame($enchantment, $map->fromId($id));
		self::assertSame($maxLevel, $enchantment->getMaxLevel());
		$parser = StringToEnchantmentParser::getInstance();
		self::assertSame($enchantment, $parser->parse($name));
		self::assertSame($enchantment, $parser->parse("minecraft:" . $name));

		$book = EnchantingHelper::enchantItem(VanillaItems::BOOK(), [new EnchantmentInstance($enchantment, $maxLevel)]);
		self::assertInstanceOf(EnchantedBook::class, $book);
		$codec = new LittleEndianNbtSerializer();
		$bytes = $codec->write(new TreeRoot($book->nbtSerialize()));
		$nbt = $codec->read($bytes)->mustGetCompoundTag();
		$stored = $nbt->getCompoundTag(SavedItemData::TAG_TAG)?->getListTag(Item::TAG_ENCH, CompoundTag::class);
		self::assertInstanceOf(ListTag::class, $stored);
		self::assertCount(1, $stored);
		self::assertSame($id, $stored->get(0)->getShort("id"));
		self::assertSame($maxLevel, $stored->get(0)->getShort("lvl"));
		$restored = Item::nbtDeserialize($nbt);
		self::assertInstanceOf(EnchantedBook::class, $restored);
		self::assertSame($maxLevel, $restored->getEnchantmentLevel($enchantment));
	}

	/** @return iterable<string, array{Item, Enchantment, bool, bool}> */
	public static function itemCompatibility() : iterable{
		yield "sword smite" => [VanillaItems::DIAMOND_SWORD(), Enchantments::SMITE(), true, true];
		yield "sword looting" => [VanillaItems::DIAMOND_SWORD(), Enchantments::LOOTING(), true, true];
		yield "axe sharpness" => [VanillaItems::DIAMOND_AXE(), Enchantments::SHARPNESS(), true, true];
		yield "axe smite" => [VanillaItems::DIAMOND_AXE(), Enchantments::SMITE(), true, true];
		yield "axe bane" => [VanillaItems::DIAMOND_AXE(), Enchantments::BANE_OF_ARTHROPODS(), true, true];
		yield "axe looting" => [VanillaItems::DIAMOND_AXE(), Enchantments::LOOTING(), false, false];
		yield "pickaxe loot" => [VanillaItems::DIAMOND_PICKAXE(), Enchantments::LOOTING(), false, false];
		yield "boots thorns" => [VanillaItems::IRON_BOOTS(), Enchantments::THORNS(), true, true];
		yield "mace smite" => [VanillaItems::MACE(), Enchantments::SMITE(), true, true];
		yield "mace bane" => [VanillaItems::MACE(), Enchantments::BANE_OF_ARTHROPODS(), true, true];
		yield "mace density" => [VanillaItems::MACE(), Enchantments::DENSITY(), true, true];
		yield "mace breach" => [VanillaItems::MACE(), Enchantments::BREACH(), true, true];
		yield "mace fire aspect" => [VanillaItems::MACE(), Enchantments::FIRE_ASPECT(), true, true];
		yield "mace wind burst" => [VanillaItems::MACE(), Enchantments::WIND_BURST(), false, true];
		yield "mace knockback" => [VanillaItems::MACE(), Enchantments::KNOCKBACK(), false, false];
		yield "spear lunge" => [VanillaItems::IRON_SPEAR(), Enchantments::LUNGE(), true, true];
		yield "spear wind burst" => [VanillaItems::IRON_SPEAR(), Enchantments::WIND_BURST(), false, false];
		yield "trident loyalty" => [VanillaItems::TRIDENT(), Enchantments::LOYALTY(), true, true];
		yield "trident channeling" => [VanillaItems::TRIDENT(), Enchantments::CHANNELING(), true, true];
		yield "trident riptide" => [VanillaItems::TRIDENT(), Enchantments::RIPTIDE(), true, true];
		yield "trident impaling" => [VanillaItems::TRIDENT(), Enchantments::IMPALING(), true, true];
		yield "crossbow multishot" => [VanillaItems::CROSSBOW(), Enchantments::MULTISHOT(), true, true];
		yield "crossbow piercing" => [VanillaItems::CROSSBOW(), Enchantments::PIERCING(), true, true];
		yield "crossbow quick charge" => [VanillaItems::CROSSBOW(), Enchantments::QUICK_CHARGE(), true, true];
		yield "bow quick charge" => [VanillaItems::BOW(), Enchantments::QUICK_CHARGE(), false, false];
		yield "fishing rod luck" => [VanillaItems::FISHING_ROD(), Enchantments::LUCK_OF_THE_SEA(), true, true];
		yield "fishing rod lure" => [VanillaItems::FISHING_ROD(), Enchantments::LURE(), true, true];
		yield "boots depth strider" => [VanillaItems::DIAMOND_BOOTS(), Enchantments::DEPTH_STRIDER(), true, true];
		yield "boots frost walker" => [VanillaItems::DIAMOND_BOOTS(), Enchantments::FROST_WALKER(), false, true];
		yield "boots soul speed" => [VanillaItems::DIAMOND_BOOTS(), Enchantments::SOUL_SPEED(), false, true];
		yield "leggings swift sneak" => [VanillaItems::DIAMOND_LEGGINGS(), Enchantments::SWIFT_SNEAK(), false, true];
		yield "helmet binding" => [VanillaItems::DIAMOND_HELMET(), Enchantments::BINDING(), false, true];
		yield "sword binding" => [VanillaItems::DIAMOND_SWORD(), Enchantments::BINDING(), false, false];
		yield "bow vanishing" => [VanillaItems::BOW(), Enchantments::VANISHING(), false, true];
	}

	#[DataProvider("itemCompatibility")]
	public function testPrimaryAndSecondaryItems(Item $item, Enchantment $enchantment, bool $table, bool $anvil) : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		self::assertSame($table, in_array($enchantment, $registry->getPrimaryEnchantmentsForItem($item), true));
		self::assertSame($anvil, $registry->isAvailableForItem($enchantment, $item));
		self::assertSame($anvil, in_array($enchantment, $registry->getAllEnchantmentsForItem($item), true));
	}

	public function testBooksOnlyRollNonTreasureEnchantmentsAtTheTable() : void{
		$registry = AvailableEnchantmentRegistry::getInstance();
		$book = VanillaItems::BOOK();
		$primary = $registry->getPrimaryEnchantmentsForItem($book);
		$all = $registry->getAllEnchantmentsForItem($book);
		$treasure = [
			Enchantments::FROST_WALKER(),
			Enchantments::MENDING(),
			Enchantments::BINDING(),
			Enchantments::VANISHING(),
			Enchantments::SOUL_SPEED(),
			Enchantments::SWIFT_SNEAK(),
			Enchantments::WIND_BURST(),
		];
		self::assertCount(42, $all);
		self::assertCount(35, $primary);
		foreach(self::bedrockEnchantments() as $name => [, , $enchantment]){
			self::assertContains($enchantment, $all, $name);
			self::assertSame(!in_array($enchantment, $treasure, true), in_array($enchantment, $primary, true), $name);
		}
	}

	public function testEnchantmentConflictsWorkInBothDirections() : void{
		$conflicts = [
			[Enchantments::PROTECTION(), Enchantments::FIRE_PROTECTION(), Enchantments::BLAST_PROTECTION(), Enchantments::PROJECTILE_PROTECTION()],
			[Enchantments::INFINITY(), Enchantments::MENDING()],
			[Enchantments::FORTUNE(), Enchantments::SILK_TOUCH()],
			[Enchantments::SHARPNESS(), Enchantments::SMITE(), Enchantments::BANE_OF_ARTHROPODS(), Enchantments::DENSITY(), Enchantments::BREACH()],
			[Enchantments::FROST_WALKER(), Enchantments::DEPTH_STRIDER()],
			[Enchantments::PIERCING(), Enchantments::MULTISHOT()],
			[Enchantments::RIPTIDE(), Enchantments::LOYALTY()],
			[Enchantments::RIPTIDE(), Enchantments::CHANNELING()],
		];
		foreach($conflicts as $group){
			for($i = 0, $groupSize = count($group); $i < $groupSize; ++$i){
				for($j = $i + 1; $j < $groupSize; ++$j){
					self::assertFalse($group[$i]->isCompatibleWith($group[$j]));
					self::assertFalse($group[$j]->isCompatibleWith($group[$i]));
				}
			}
		}

		// Sharing an exclusion does not make the other enchantments in the set mutually exclusive.
		foreach([
			[Enchantments::LOYALTY(), Enchantments::CHANNELING()],
			[Enchantments::RIPTIDE(), Enchantments::IMPALING()],
			[Enchantments::QUICK_CHARGE(), Enchantments::PIERCING()],
			[Enchantments::QUICK_CHARGE(), Enchantments::MULTISHOT()],
			[Enchantments::WIND_BURST(), Enchantments::DENSITY()],
			[Enchantments::WIND_BURST(), Enchantments::BREACH()],
			[Enchantments::SOUL_SPEED(), Enchantments::DEPTH_STRIDER()],
			[Enchantments::SOUL_SPEED(), Enchantments::FROST_WALKER()],
		] as [$first, $second]){
			self::assertTrue($first->isCompatibleWith($second));
			self::assertTrue($second->isCompatibleWith($first));
		}
	}
}
