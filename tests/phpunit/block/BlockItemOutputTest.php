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

use PHPUnit\Framework\TestCase;
use pocketmine\block\inventory\BrewingStandInventory;
use pocketmine\block\inventory\ShulkerBoxInventory;
use pocketmine\block\tile\BrewingStand as TileBrewingStand;
use pocketmine\block\utils\BlockItemOutput;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\Position;
use pocketmine\world\World;

final class BlockItemOutputTest extends TestCase{
	public function testShulkerBoxRejectsNestedShulkers() : void{
		$target = new ShulkerBoxInventory(new Position(0, 0, 0, null));
		foreach([VanillaBlocks::SHULKER_BOX()->asItem(), VanillaBlocks::DYED_SHULKER_BOX()->asItem()] as $item){
			self::assertFalse(BlockItemOutput::canInsert($target, $item, Facing::DOWN, hopper: true));
			self::assertSame([$item], BlockItemOutput::insert($target, $item, Facing::DOWN, hopper: true));
		}
		self::assertSame([], $target->getContents());
		$item = VanillaItems::APPLE()->setCount(5);
		$target->setMaxStackSize(1);
		for($slot = 1; $slot < $target->getSize(); ++$slot){
			$target->setItem($slot, VanillaItems::STICK());
		}
		self::assertTrue(BlockItemOutput::canInsert($target, $item, Facing::DOWN, hopper: true));
		self::assertSame(4, BlockItemOutput::insert($target, $item, Facing::DOWN, hopper: true)[0]->getCount());
		self::assertTrue($target->getItem(0)->equalsExact(VanillaItems::APPLE()));
	}

	public function testBrewingStandInventoryIsOnlyAvailableToHoppers() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$tile = new TileBrewingStand($world, Vector3::zero());
		$world->method("getTileAt")->willReturn($tile);
		$position = $tile->getPosition();
		$fuel = VanillaItems::BLAZE_POWDER();

		self::assertNull(BlockItemOutput::getInventory($tile));
		self::assertSame($tile->getInventory(), BlockItemOutput::getInventory($tile, hopper: true));
		self::assertNull(BlockItemOutput::getTransferInventory($position));
		self::assertSame($tile->getInventory(), BlockItemOutput::getTransferInventory($position, hopper: true));
		self::assertFalse(BlockItemOutput::canInsert($tile->getInventory(), $fuel, Facing::EAST));
		self::assertSame([$fuel], BlockItemOutput::insert($tile->getInventory(), $fuel, Facing::EAST));
	}

	public function testBrewingStandAcceptsRegisteredIngredientsFromAbove() : void{
		$manager = new CraftingManager();
		$server = self::createStub(Server::class);
		$server->method("getCraftingManager")->willReturn($manager);
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		$target = new BrewingStandInventory(new Position(0, 0, 0, $world));
		$netherWart = VanillaBlocks::NETHER_WART()->asItem();

		self::assertFalse(BlockItemOutput::canInsert($target, $netherWart, Facing::DOWN, hopper: true));
		$nativeRecipes = CraftingManagerFromDataHelper::make(BedrockDataFiles::RECIPES);
		foreach($nativeRecipes->getPotionTypeRecipes() as $recipe){
			$manager->registerPotionTypeRecipe($recipe);
		}
		foreach($nativeRecipes->getPotionContainerChangeRecipes() as $recipe){
			$manager->registerPotionContainerChangeRecipe($recipe);
		}

		foreach([$netherWart, VanillaItems::GUNPOWDER(), VanillaItems::BLAZE_POWDER()] as $ingredient){
			self::assertTrue(BlockItemOutput::canInsert($target, $ingredient, Facing::DOWN, hopper: true));
			self::assertSame([], BlockItemOutput::insert($target, $ingredient, Facing::DOWN, hopper: true));
			self::assertTrue($target->getItem(BrewingStandInventory::SLOT_INGREDIENT)->equalsExact($ingredient));
			self::assertTrue($target->isSlotEmpty(BrewingStandInventory::SLOT_FUEL));
			$target->clear(BrewingStandInventory::SLOT_INGREDIENT);
		}
		foreach([VanillaItems::APPLE(), VanillaItems::POTION(), VanillaItems::GLASS_BOTTLE()] as $item){
			self::assertFalse(BlockItemOutput::canInsert($target, $item, Facing::DOWN, hopper: true));
			self::assertSame([$item], BlockItemOutput::insert($target, $item, Facing::DOWN, hopper: true));
		}
	}

	public function testBrewingStandSideInsertionUsesFuelAndSingleBottleSlots() : void{
		$target = new BrewingStandInventory(new Position(0, 0, 0, null));
		$bottles = VanillaItems::GLASS_BOTTLE()->setCount(4);
		$fuel = VanillaItems::BLAZE_POWDER()->setCount(3);

		$ingredient = VanillaBlocks::NETHER_WART()->asItem();
		foreach([$bottles, $fuel, VanillaItems::POTION(), $ingredient] as $item){
			self::assertFalse(BlockItemOutput::canInsert($target, $item, Facing::UP, hopper: true));
			self::assertSame([$item], BlockItemOutput::insert($target, $item, Facing::UP, hopper: true));
		}
		self::assertFalse(BlockItemOutput::canInsert($target, $ingredient, Facing::SOUTH, hopper: true));
		self::assertSame([$ingredient], BlockItemOutput::insert($target, $ingredient, Facing::SOUTH, hopper: true));

		self::assertTrue(BlockItemOutput::canInsert($target, $fuel, Facing::NORTH, hopper: true));
		self::assertSame([], BlockItemOutput::insert($target, $fuel, Facing::NORTH, hopper: true));
		self::assertTrue($target->getItem(BrewingStandInventory::SLOT_FUEL)->equalsExact($fuel));
		self::assertTrue($target->isSlotEmpty(BrewingStandInventory::SLOT_INGREDIENT));

		self::assertTrue(BlockItemOutput::canInsert($target, $bottles, Facing::SOUTH, hopper: true));
		self::assertSame(3, BlockItemOutput::insert($target, $bottles, Facing::SOUTH, hopper: true)[0]->getCount());
		self::assertTrue($target->getItem(BrewingStandInventory::SLOT_BOTTLE_LEFT)->equalsExact(VanillaItems::GLASS_BOTTLE()));
		self::assertTrue($target->isSlotEmpty(BrewingStandInventory::SLOT_BOTTLE_MIDDLE));

		self::assertSame([], BlockItemOutput::insert($target, VanillaItems::POTION(), Facing::WEST, hopper: true));
		self::assertSame([], BlockItemOutput::insert($target, VanillaItems::SPLASH_POTION(), Facing::EAST, hopper: true));
		self::assertTrue($target->getItem(BrewingStandInventory::SLOT_BOTTLE_MIDDLE)->equalsExact(VanillaItems::POTION()));
		self::assertTrue($target->getItem(BrewingStandInventory::SLOT_BOTTLE_RIGHT)->equalsExact(VanillaItems::SPLASH_POTION()));
		$lingering = VanillaItems::LINGERING_POTION();
		self::assertFalse(BlockItemOutput::canInsert($target, $lingering, Facing::EAST, hopper: true));
		self::assertSame([$lingering], BlockItemOutput::insert($target, $lingering, Facing::EAST, hopper: true));
		$target->clear(BrewingStandInventory::SLOT_BOTTLE_MIDDLE);
		self::assertSame([], BlockItemOutput::insert($target, $lingering, Facing::EAST, hopper: true));
		self::assertTrue($target->getItem(BrewingStandInventory::SLOT_BOTTLE_MIDDLE)->equalsExact($lingering));
	}
}
