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

namespace pocketmine\network\mcpe\convert;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\nbt\tag\CompoundTag;

final class TypeConverterTest extends TestCase{

	public function testCoreItemStackToNetPreservesEnchantedItemWithoutMutatingNbt() : void{
		$converter = new TypeConverter();
		$sword = VanillaItems::DIAMOND_SWORD()
			->setCustomName("Erodia Blade")
			->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 5))
			->addEnchantment(new EnchantmentInstance(VanillaEnchantments::UNBREAKING(), 3));

		$net = $converter->coreItemStackToNet($sword);
		$decoded = $converter->netItemStackToCore($net);

		self::assertTrue($sword->equalsExact($decoded));
		self::assertSame("Erodia Blade", $decoded->getCustomName());
		self::assertSame(5, $decoded->getEnchantmentLevel(VanillaEnchantments::SHARPNESS()));
	}

	public function testCoreItemStackToNetStripsBlockEntityTagWithoutMutatingOriginal() : void{
		$converter = new TypeConverter();
		$chest = VanillaBlocks::CHEST()->asItem();
		$chest->setCustomBlockData(CompoundTag::create()->setString("CustomTileField", "secret"));

		$net = $converter->coreItemStackToNet($chest);
		$decoded = $converter->netItemStackToCore($net);

		self::assertNotNull($chest->getNamedTag()->getTag(Item::TAG_BLOCK_ENTITY_TAG));
		self::assertNull($decoded->getNamedTag()->getTag(Item::TAG_BLOCK_ENTITY_TAG));
		self::assertNotNull($decoded->getNamedTag()->getTag("___FullNbtHash___"));
	}

	public function testCoreItemStackToNetUnmappedItemDoesNotMutateOriginalTag() : void{
		$converter = new TypeConverter();
		$unmapped = (new Item(new ItemIdentifier(ItemTypeIds::newId()), "Unmapped"))
			->setCustomName("Custom Unmapped");

		$net = $converter->coreItemStackToNet($unmapped);
		$decoded = $converter->netItemStackToCore($net);

		self::assertNull($unmapped->getNamedTag()->getTag("___Id___"));
		self::assertNotNull($decoded->getNamedTag()->getTag("___Id___"));
		self::assertSame("Custom Unmapped", $decoded->getCustomName());
	}
}
