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

namespace pocketmine\inventory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\inventory\AnvilInventory;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\AnvilRecipe;
use pocketmine\entity\AttributeMap;
use pocketmine\entity\ExperienceManager;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\player\PlayerExperienceChangeEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\transaction\action\DropItemAction;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\AnvilTransaction;
use pocketmine\inventory\transaction\TransactionCancelledException;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\handler\ItemStackRequestExecutor;
use pocketmine\network\mcpe\handler\ItemStackRequestProcessException;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeOptionalStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use pocketmine\player\Player;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Position;
use pocketmine\world\World;
use function intdiv;
use function str_repeat;

final class AnvilTest extends TestCase{
	use PlayerStubTrait;

	private static function withRepairCost(Item $item, int $cost) : Item{
		$item->setNamedTag($item->getNamedTag()->setInt("RepairCost", $cost));
		return $item;
	}

	public function testImpalingUsesBedrockCost() : void{
		$enchantment = new EnchantmentInstance(VanillaEnchantments::IMPALING(), 5);
		self::assertSame(5, AnvilRecipe::calculate(VanillaItems::TRIDENT(), VanillaItems::ENCHANTED_BOOK()->addEnchantment($enchantment), null)?->levelCost);
		self::assertSame(10, AnvilRecipe::calculate(VanillaItems::TRIDENT(), VanillaItems::TRIDENT()->addEnchantment($enchantment), null)?->levelCost);
	}

	/** @return iterable<string, array{Durable, Item, Item}> */
	public static function repairMaterials() : iterable{
		yield "iron tools" => [VanillaItems::IRON_SWORD(), VanillaItems::IRON_INGOT(), VanillaItems::GOLD_INGOT()];
		yield "wood tools" => [VanillaItems::WOODEN_AXE(), VanillaBlocks::BIRCH_PLANKS()->asItem(), VanillaBlocks::BIRCH_LOG()->asItem()];
		yield "stone tools" => [VanillaItems::STONE_PICKAXE(), VanillaBlocks::COBBLED_DEEPSLATE()->asItem(), VanillaBlocks::STONE()->asItem()];
		yield "chain armour" => [VanillaItems::CHAINMAIL_BOOTS(), VanillaItems::IRON_INGOT(), VanillaBlocks::CHAIN()->asItem()];
		yield "elytra" => [VanillaItems::ELYTRA(), VanillaItems::PHANTOM_MEMBRANE(), VanillaItems::LEATHER()];
		yield "shield" => [VanillaItems::SHIELD(), VanillaBlocks::OAK_PLANKS()->asItem(), VanillaItems::IRON_INGOT()];
		yield "mace" => [VanillaItems::MACE(), VanillaItems::BREEZE_ROD(), VanillaItems::IRON_INGOT()];
	}

	#[DataProvider("repairMaterials")]
	public function testMaterialRepairsOneQuarterPerUnitAndConsumeOnlyRequiredUnits(Durable $input, Item $material, Item $wrongMaterial) : void{
		$damage = intdiv($input->getMaxDurability(), 4) + 1;
		$input->setDamage($damage);
		$material->setCount(5);
		$recipe = AnvilRecipe::calculate($input, $material, null);
		self::assertNotNull($recipe);
		self::assertSame(2, $recipe->materialCount);
		self::assertSame(2, $recipe->levelCost);
		self::assertInstanceOf(Durable::class, $recipe->result);
		self::assertSame(0, $recipe->result->getDamage());
		self::assertSame($damage, $input->getDamage());
		self::assertSame(5, $material->getCount());
		self::assertNull(AnvilRecipe::calculate($input, $wrongMaterial, null));
	}

	public function testCombiningToolsRepairsAndRaisesSharedEnchantmentAndWorkPenalty() : void{
		$input = VanillaItems::IRON_SWORD();
		$sacrifice = VanillaItems::IRON_SWORD();
		$max = $input->getMaxDurability();
		$input->setDamage($max - 10)->setCustomName("First blade");
		$sacrifice->setDamage($max - 15);
		foreach([$input, $sacrifice] as $sword){
			$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 2));
		}
		self::withRepairCost($input, 1);
		self::withRepairCost($sacrifice, 3);

		$recipe = AnvilRecipe::calculate($input, $sacrifice, null);
		self::assertNotNull($recipe);
		self::assertInstanceOf(Durable::class, $recipe->result);
		self::assertSame($max - 25 - intdiv($max * 12, 100), $recipe->result->getDamage());
		self::assertSame("First blade", $recipe->result->getCustomName());
		self::assertSame(3, $recipe->result->getEnchantmentLevel(VanillaEnchantments::SHARPNESS()));
		self::assertSame(7, $recipe->result->getNamedTag()->getInt("RepairCost"));
		self::assertSame(1, $recipe->materialCount);
		self::assertSame(7, $recipe->levelCost);
		self::assertSame(1, $input->getNamedTag()->getInt("RepairCost"));
	}

	public function testEnchantedBookSkipsConflictsAndChargesOnlyForGainedCompatibleLevels() : void{
		$pickaxe = VanillaItems::DIAMOND_PICKAXE();
		$pickaxe->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SILK_TOUCH(), 1));
		$pickaxe->addEnchantment(new EnchantmentInstance(VanillaEnchantments::EFFICIENCY(), 2));
		$book = VanillaItems::ENCHANTED_BOOK();
		$book->addEnchantment(new EnchantmentInstance(VanillaEnchantments::FORTUNE(), 3));
		$book->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROTECTION(), 2));
		$book->addEnchantment(new EnchantmentInstance(VanillaEnchantments::EFFICIENCY(), 4));

		$recipe = AnvilRecipe::calculate($pickaxe, $book, null);
		self::assertNotNull($recipe);
		self::assertSame(1, $recipe->materialCount);
		self::assertSame(2, $recipe->levelCost);
		self::assertSame(4, $recipe->result->getEnchantmentLevel(VanillaEnchantments::EFFICIENCY()));
		self::assertTrue($recipe->result->hasEnchantment(VanillaEnchantments::SILK_TOUCH()));
		self::assertFalse($recipe->result->hasEnchantment(VanillaEnchantments::FORTUNE()));
		self::assertFalse($recipe->result->hasEnchantment(VanillaEnchantments::PROTECTION()));

		$book->removeEnchantment(VanillaEnchantments::EFFICIENCY());
		self::assertNull(AnvilRecipe::calculate($pickaxe, $book, null));
	}

	public function testEnchantedBookCannotBeAppliedToAPlainBook() : void{
		$enchanted = VanillaItems::ENCHANTED_BOOK();
		$enchanted->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 2));
		self::assertNull(AnvilRecipe::calculate(VanillaItems::BOOK(), $enchanted, null));
		self::assertNull(AnvilRecipe::calculate(VanillaItems::BOOK(), $enchanted, "Renamed"));

		$combined = AnvilRecipe::calculate($enchanted, $enchanted, null);
		self::assertNotNull($combined);
		self::assertSame(3, $combined->result->getEnchantmentLevel(VanillaEnchantments::SHARPNESS()));
	}

	public function testTwoUndamagedToolsNeedAnActualChange() : void{
		$tool = VanillaItems::IRON_SWORD();
		self::assertNull(AnvilRecipe::calculate($tool, $tool, null));
		$recipe = AnvilRecipe::calculate($tool, $tool, "Blade");
		self::assertNotNull($recipe);
		self::assertSame("Blade", $recipe->result->getCustomName());
		self::assertSame(1, $recipe->levelCost);
		self::assertSame(1, $recipe->materialCount);
		self::assertNull(AnvilRecipe::calculate($tool, VanillaItems::IRON_INGOT(), "Blade"));
	}

	public function testRenameOnlyKeepsWholeStackAndPriorWorkAndCanClearTheName() : void{
		$input = self::withRepairCost(VanillaItems::BOOK()->setCount(64), 7);
		$renamed = AnvilRecipe::calculate($input, VanillaItems::AIR(), "Érodia");
		self::assertNotNull($renamed);
		self::assertSame(64, $renamed->result->getCount());
		self::assertSame("Érodia", $renamed->result->getCustomName());
		self::assertSame(0, $renamed->materialCount);
		self::assertSame(8, $renamed->levelCost);
		self::assertSame(7, $renamed->result->getNamedTag()->getInt("RepairCost"));
		self::assertSame("", $input->getCustomName());
		self::assertNull(AnvilRecipe::calculate($renamed->result, VanillaItems::AIR(), "Érodia"));

		$cleared = AnvilRecipe::calculate($renamed->result, VanillaItems::AIR(), " ");
		self::assertNotNull($cleared);
		self::assertTrue($cleared->result->equalsExact($input));
	}

	public function testExistingNameOutsideRenameLimitsDoesNotPreventRepair() : void{
		foreach([str_repeat("a", 31), "Line 1\nLine 2"] as $name){
			$input = VanillaItems::IRON_SWORD()->setDamage(95)->setCustomName($name);
			$recipe = AnvilRecipe::calculate($input, VanillaItems::IRON_INGOT()->setCount(4), $name);
			self::assertNotNull($recipe);
			self::assertSame($name, $recipe->result->getCustomName());
			self::assertSame(2, $recipe->levelCost);
			self::assertNull(AnvilRecipe::calculate(VanillaItems::IRON_SWORD()->setDamage(95), VanillaItems::IRON_INGOT()->setCount(4), $name));
			self::assertNull(AnvilRecipe::calculate($input, VanillaItems::AIR(), $name));
		}
	}

	public function testRenameLengthCountsUnicodeCharactersAndRejectsControlsAndMalformedInput() : void{
		$book = VanillaItems::BOOK();
		$air = VanillaItems::AIR();
		self::assertNotNull(AnvilRecipe::calculate($book, $air, str_repeat("é", 30)));
		self::assertNull(AnvilRecipe::calculate($book, $air, str_repeat("é", 31)));
		self::assertNull(AnvilRecipe::calculate($book, $air, "Line\nbreak"));
		self::assertNull(AnvilRecipe::calculate($book, $air, "\xc3"));
		self::assertNull(AnvilRecipe::calculate($book, $air, null));
	}

	/** @return array{AnvilInventory, Player&Stub, ExperienceManager, SimpleInventory} */
	private static function createFixture(Item $input, Item $material, int $level, bool $finiteResources = true) : array{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::ANVIL());
		$anvil = new AnvilInventory(new Position(0, 0, 0, $world));
		$anvil->setItem(AnvilInventory::SLOT_INPUT, $input);
		$anvil->setItem(AnvilInventory::SLOT_MATERIAL, $material);
		$player = self::createPlayerStub();
		$player->method("getCurrentWindow")->willReturn($anvil);
		$player->method("getWorld")->willReturn($world);
		$player->method("canInteract")->willReturn(true);
		$player->method("hasFiniteResources")->willReturn($finiteResources);
		$player->method("getAttributeMap")->willReturn(new AttributeMap());
		$xp = new ExperienceManager($player);
		$xp->setXpAndProgressNoEvent($level, 0.5);
		$player->method("getXpManager")->willReturn($xp);
		return [$anvil, $player, $xp, new SimpleInventory(1)];
	}

	private static function renameTransaction(Player $source, AnvilInventory $anvil, SimpleInventory $destination, string $name) : AnvilTransaction{
		$input = $anvil->getItem(AnvilInventory::SLOT_INPUT);
		$transaction = new AnvilTransaction($source, $anvil, $name);
		$transaction->addAction(new SlotChangeAction($anvil, AnvilInventory::SLOT_INPUT, $input, VanillaItems::AIR()));
		$transaction->addAction(new SlotChangeAction($destination, 0, VanillaItems::AIR(), (clone $input)->setCustomName($name)));
		return $transaction;
	}

	private static function openWindow(Player $source, AnvilInventory $anvil) : PlayerInventory{
		$inventory = new PlayerInventory($source);
		(new \ReflectionProperty(Player::class, "inventory"))->setValue($source, $inventory);
		(new \ReflectionProperty(Player::class, "currentWindow"))->setValue($source, $anvil);
		(new \ReflectionProperty(Player::class, "cursorInventory"))->setValue($source, new PlayerCursorInventory($source));
		(new \ReflectionProperty(Player::class, "craftingGrid"))->setValue($source, new PlayerCraftingInventory($source));
		return $inventory;
	}

	public function testCancelledEvacuationReturnsInputsAndDropsOnlyOverflow() : void{
		$sword = VanillaItems::DIAMOND_SWORD();
		$diamonds = VanillaItems::DIAMOND()->setCount(3);
		[$anvil, $source] = self::createFixture($sword, $diamonds, 10);
		$inventory = self::openWindow($source, $anvil);
		for($i = 1; $i < $inventory->getSize(); ++$i){
			$inventory->setItem($i, VanillaItems::BOOK()->setCount(64));
		}
		$drops = [];
		$source->method("dropItem")->willReturnCallback(static function(Item $item) use (&$drops) : void{
			$drops[] = $item;
		});
		$listener = new RegisteredListener(
			static function(InventoryTransactionEvent $event) : void{ $event->cancel(); },
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$handlers->register($listener);
		try{
			(new \ReflectionMethod(Player::class, "removeCurrentWindow"))->invoke($source);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertTrue($inventory->getItem(0)->equalsExact($sword));
		self::assertCount(1, $drops);
		self::assertTrue($drops[0]->equalsExact($diamonds));
		self::assertSame([], $anvil->getContents());
	}

	public function testClosingRechecksSlotsAfterPluginChangesDestinationAndClosesAgain() : void{
		$sword = VanillaItems::DIAMOND_SWORD();
		$diamonds = VanillaItems::DIAMOND()->setCount(3);
		[$anvil, $source] = self::createFixture($sword, $diamonds, 10);
		$inventory = self::openWindow($source, $anvil);
		$close = new \ReflectionMethod(Player::class, "removeCurrentWindow");
		$listener = new RegisteredListener(
			static function(InventoryTransactionEvent $event) use ($close, $source, $inventory) : void{
				self::assertTrue($inventory->isSlotEmpty(0));
				$inventory->setItem(0, VanillaItems::APPLE());
				$close->invoke($source);
			},
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$handlers->register($listener);
		try{
			$close->invoke($source);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertSame([], $anvil->getContents());
		self::assertCount(3, $inventory->getContents());
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertTrue($inventory->getItem(1)->equalsExact($sword));
		self::assertTrue($inventory->getItem(2)->equalsExact($diamonds));
	}

	public function testItemsAreReturnedBeforeAPlayerKickedDuringClosingIsSaved() : void{
		$sword = VanillaItems::DIAMOND_SWORD();
		$diamonds = VanillaItems::DIAMOND()->setCount(3);
		[$anvil, $source] = self::createFixture($sword, $diamonds, 10);
		$inventory = self::openWindow($source, $anvil);
		$close = new \ReflectionMethod(Player::class, "removeCurrentWindow");
		$saved = null;
		$listener = new RegisteredListener(
			//disconnecting closes the window and saves the player before the event returns
			static function(InventoryTransactionEvent $event) use ($close, $source, $inventory, &$saved) : void{
				$close->invoke($source);
				$saved = $inventory->getContents();
			},
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$handlers->register($listener);
		try{
			$close->invoke($source);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertIsArray($saved);
		foreach([$saved, $inventory->getContents()] as $contents){
			self::assertCount(2, $contents);
			self::assertTrue($contents[0]->equalsExact($sword));
			self::assertTrue($contents[1]->equalsExact($diamonds));
		}
		self::assertSame([], $anvil->getContents());
	}

	public function testCloseOnFirstSlotNotificationReturnsOnlyUnusedMaterials() : void{
		$input = VanillaItems::IRON_SWORD()->setDamage(95);
		$material = VanillaItems::IRON_INGOT()->setCount(4);
		[$anvil, $source, $xp, $destination] = self::createFixture($input, $material, 10);
		$inventory = self::openWindow($source, $anvil);
		$recipe = AnvilRecipe::calculate($input, $material, null);
		self::assertNotNull($recipe);
		$transaction = new AnvilTransaction($source, $anvil, null);
		$transaction->addAction(new SlotChangeAction($anvil, 0, $input, VanillaItems::AIR()));
		$transaction->addAction(new SlotChangeAction($anvil, 1, $material, (clone $material)->setCount(2)));
		$transaction->addAction(new SlotChangeAction($destination, 0, VanillaItems::AIR(), $recipe->result));
		$closed = false;
		$anvil->getListeners()->add(CallbackInventoryListener::onAnyChange(static function(Inventory $window) use ($source, &$closed) : void{
			if(!$closed){
				$closed = true;
				(new \ReflectionMethod(Player::class, "removeCurrentWindow"))->invoke($source);
			}
		}));
		$transaction->execute();
		self::assertSame(8, $xp->getXpLevel());
		self::assertTrue($destination->getItem(0)->equalsExact($recipe->result));
		self::assertSame([], $anvil->getContents());
		self::assertCount(1, $inventory->getContents());
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::IRON_INGOT()->setCount(2)));
	}

	public function testListenersCanAddItemsWithoutLosingTheResultOrTheirOwnItem() : void{
		foreach([1, 2] as $size){
			[$anvil, $source, $xp] = self::createFixture(VanillaItems::BOOK(), VanillaItems::AIR(), 10);
			$destination = new SimpleInventory($size);
			$remaining = [];
			$anvil->getListeners()->add(CallbackInventoryListener::onAnyChange(static function(Inventory $window) use ($destination, &$remaining) : void{
				$remaining = $destination->addItem(VanillaItems::APPLE());
			}));
			self::renameTransaction($source, $anvil, $destination, "New name")->execute();
			self::assertTrue($destination->getItem(0)->equalsExact(VanillaItems::BOOK()->setCustomName("New name")));
			self::assertCount(2 - $size, $remaining);
			self::assertTrue(($remaining[0] ?? $destination->getItem(1))->equalsExact(VanillaItems::APPLE()));
			self::assertSame(9, $xp->getXpLevel());
		}
	}

	public function testRenameCanFillExistingStackAndPlaceRestInAnotherSlot() : void{
		[$anvil, $source, $xp] = self::createFixture(VanillaItems::BOOK()->setCount(16), VanillaItems::AIR(), 10);
		$destination = new SimpleInventory(2);
		$book = VanillaItems::BOOK()->setCustomName("Erodia");
		$destination->setItem(0, (clone $book)->setCount(60));
		$manager = self::createStub(InventoryManager::class);
		$manager->method("locateWindowAndSlot")->willReturnMap([
			[ContainerIds::UI, 1, [$anvil, AnvilInventory::SLOT_INPUT]],
			[ContainerIds::INVENTORY, 0, [$destination, 0]],
			[ContainerIds::INVENTORY, 1, [$destination, 1]]
		]);
		$slot = static fn(int $id, int $index) => new ItemStackRequestSlotInfo(new FullContainerName($id), $index, -1);
		$created = $slot(ContainerUIIds::CREATED_OUTPUT, UIInventorySlotOffset::CREATED_ITEM_OUTPUT);
		$request = new ItemStackRequest(-1, [
			new CraftRecipeOptionalStackRequestAction(0, 0),
			new CraftingConsumeInputStackRequestAction(16, $slot(ContainerUIIds::ANVIL_INPUT, 1)),
			new TakeStackRequestAction(4, $created, $slot(ContainerUIIds::HOTBAR, 0)),
			new TakeStackRequestAction(12, $created, $slot(ContainerUIIds::HOTBAR, 1))
		], ["Erodia"], 0);
		$transaction = (new ItemStackRequestExecutor($source, $manager, $request))->generateInventoryTransaction();
		self::assertInstanceOf(AnvilTransaction::class, $transaction);
		$transaction->execute();
		self::assertSame(9, $xp->getXpLevel());
		self::assertSame([], $anvil->getContents());
		self::assertTrue($destination->getItem(0)->equalsExact((clone $book)->setCount(64)));
		self::assertTrue($destination->getItem(1)->equalsExact((clone $book)->setCount(12)));
	}

	/** @return iterable<string, array{int, int, bool, bool}> */
	public static function experienceLimits() : iterable{
		yield "exact cost" => [38, 39, true, true];
		yield "insufficient experience" => [38, 38, true, false];
		yield "too expensive despite experience" => [39, 100, true, false];
		yield "creative bypasses cost" => [39, 0, false, true];
	}

	#[DataProvider("experienceLimits")]
	public function testExperienceLimits(int $priorCost, int $level, bool $finiteResources, bool $allowed) : void{
		$input = self::withRepairCost(VanillaItems::BOOK()->setCount(32), $priorCost);
		[$anvil, $source, $xp, $destination] = self::createFixture($input, VanillaItems::AIR(), $level, $finiteResources);
		$transaction = self::renameTransaction($source, $anvil, $destination, "New name");
		try{
			$transaction->execute();
			self::assertTrue($allowed);
		}catch(TransactionValidationException $e){
			self::assertFalse($allowed);
			self::assertStringContainsString("too expensive", $e->getMessage());
		}

		self::assertSame($allowed, $transaction->hasExecuted());
		self::assertSame($allowed && $finiteResources ? $level - $priorCost - 1 : $level, $xp->getXpLevel());
		self::assertSame(0.5, $xp->getXpProgress());
		self::assertSame($allowed, $anvil->isSlotEmpty(AnvilInventory::SLOT_INPUT));
		self::assertSame(!$allowed, $destination->isSlotEmpty(0));
	}

	public function testDroppingResultChecksCancellationBeforePayment() : void{
		$input = VanillaItems::BOOK();
		[$anvil, $source, $xp] = self::createFixture($input, VanillaItems::AIR(), 10);
		$transaction = new AnvilTransaction($source, $anvil, "Renamed");
		$result = (clone $input)->setCustomName("Renamed");
		$transaction->addAction(new DropItemAction($result));
		$transaction->addAction(new SlotChangeAction($anvil, AnvilInventory::SLOT_INPUT, $input, VanillaItems::AIR()));
		$drops = [];
		$source->method("dropItem")->willReturnCallback(static function(Item $item) use (&$drops) : void{
			$drops[] = $item;
		});
		$listener = new RegisteredListener(
			static function(PlayerDropItemEvent $event) : void{ $event->cancel(); },
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(PlayerDropItemEvent::class);
		$handlers->register($listener);
		try{
			$transaction->execute();
			self::fail("A cancelled drop must not consume the input or XP");
		}catch(TransactionCancelledException){
			self::assertSame(10, $xp->getXpLevel());
			self::assertSame([], $drops);
			self::assertTrue($anvil->getItem(AnvilInventory::SLOT_INPUT)->equalsExact($input));
		}finally{
			$handlers->unregister($listener);
		}
		$transaction->execute();
		self::assertSame(9, $xp->getXpLevel());
		self::assertTrue($anvil->isSlotEmpty(AnvilInventory::SLOT_INPUT));
		self::assertCount(1, $drops);
		self::assertTrue($drops[0]->equalsExact($result));
	}

	public function testCancellingInventoryTransactionLeavesSlotsAndExperienceUntouched() : void{
		$input = VanillaItems::BOOK();
		[$anvil, $source, $xp, $destination] = self::createFixture($input, VanillaItems::AIR(), 10);
		$transaction = self::renameTransaction($source, $anvil, $destination, "New name");
		$listener = new RegisteredListener(
			static function(InventoryTransactionEvent $event) use ($transaction) : void{
				if($event->getTransaction() === $transaction){
					$event->cancel();
				}
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$handlers->register($listener);
		try{
			$transaction->execute();
			self::fail("A cancelled transaction was executed");
		}catch(TransactionCancelledException){
			self::assertFalse($transaction->hasExecuted());
			self::assertSame(10, $xp->getXpLevel());
			self::assertTrue($input->equalsExact($anvil->getItem(AnvilInventory::SLOT_INPUT)));
			self::assertTrue($destination->isSlotEmpty(0));
		}finally{
			$handlers->unregister($listener);
		}
	}

	public function testInvalidatedPaymentLeavesIndependentProgressChangeIntact() : void{
		[$anvil, $source, $xp, $destination] = self::createFixture(VanillaItems::BOOK(), VanillaItems::AIR(), 10);
		$transaction = self::renameTransaction($source, $anvil, $destination, "New name");
		$listener = new RegisteredListener(
			static function(PlayerExperienceChangeEvent $event) use ($xp, $destination) : void{
				$xp->setXpAndProgressNoEvent(10, 0.75);
				$destination->setItem(0, VanillaItems::APPLE());
			},
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(PlayerExperienceChangeEvent::class);
		$handlers->register($listener);
		try{
			$transaction->execute();
			self::fail("Invalidated transaction committed");
		}catch(TransactionValidationException){
			self::assertSame(10, $xp->getXpLevel());
			self::assertSame(0.75, $xp->getXpProgress());
			self::assertTrue($anvil->getItem(0)->equalsExact(VanillaItems::BOOK()));
			self::assertTrue($destination->getItem(0)->equalsExact(VanillaItems::APPLE()));
		}finally{
			$handlers->unregister($listener);
		}
	}

	#[DataProvider("experienceListeners")]
	public function testExperienceListenerCancellationOrInventoryChangeLeavesTransactionUnexecuted(bool $cancelXpEvent) : void{
		$input = VanillaItems::BOOK();
		[$anvil, $source, $xp, $destination] = self::createFixture($input, VanillaItems::AIR(), 10);
		$transaction = self::renameTransaction($source, $anvil, $destination, "New name");
		$listener = new RegisteredListener(
			static function(PlayerExperienceChangeEvent $event) use ($source, $destination, $cancelXpEvent) : void{
				if($event->getEntity() === $source){
					if($cancelXpEvent){
						$event->cancel();
					}else{
						$destination->setItem(0, VanillaItems::APPLE());
					}
				}
			},
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			false,
			new TimingsHandler("test")
		);
		$handlers = HandlerListManager::global()->getListFor(PlayerExperienceChangeEvent::class);
		$handlers->register($listener);
		try{
			$transaction->execute();
			self::fail("Transaction ran after an incompatible XP listener update");
		}catch(TransactionCancelledException|TransactionValidationException $e){
			self::assertSame($cancelXpEvent, $e instanceof TransactionCancelledException);
			self::assertFalse($transaction->hasExecuted());
			self::assertSame(10, $xp->getXpLevel());
			self::assertSame(0.5, $xp->getXpProgress());
			self::assertTrue($input->equalsExact($anvil->getItem(AnvilInventory::SLOT_INPUT)));
			self::assertTrue(($cancelXpEvent ? VanillaItems::AIR() : VanillaItems::APPLE())->equalsExact($destination->getItem(0)));
		}finally{
			$handlers->unregister($listener);
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function experienceListeners() : iterable{
		yield "XP event cancelled" => [true];
		yield "XP event replaces destination" => [false];
	}

	/** @return iterable<string, array{?int, bool, bool}> */
	public static function requestVariants() : iterable{
		yield "stack renamed from filter text" => [0, true, false];
		yield "optional request without a name" => [-1, false, true];
		yield "ordinary recipe without a name" => [null, false, true];
		yield "missing name rejected" => [1, true, false];
	}

	#[DataProvider("requestVariants")]
	public function testNetworkRequestUsesServerCalculatedResult(?int $nameIndex, bool $hasFilterText, bool $repair) : void{
		$input = $repair ? VanillaItems::IRON_SWORD()->setDamage(95) : VanillaItems::BOOK()->setCount(16);
		$material = $repair ? VanillaItems::IRON_INGOT()->setCount(4) : VanillaItems::AIR();
		[$anvil, $source, $xp, $destination] = self::createFixture($input, $material, 10);
		$manager = self::createStub(InventoryManager::class);
		$manager->method("locateWindowAndSlot")->willReturnMap([
			[ContainerIds::UI, 1, [$anvil, AnvilInventory::SLOT_INPUT]],
			[ContainerIds::UI, 2, [$anvil, AnvilInventory::SLOT_MATERIAL]],
			[ContainerIds::INVENTORY, 0, [$destination, 0]]
		]);

		$requestId = -1;
		$inputSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::ANVIL_INPUT), 1, $requestId);
		$materialSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::ANVIL_MATERIAL), 2, $requestId);
		$createdSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::CREATED_OUTPUT), UIInventorySlotOffset::CREATED_ITEM_OUTPUT, $requestId);
		$destinationSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), 0, $requestId);
		$actions = [
			$nameIndex === null ? new CraftRecipeStackRequestAction(0, 1) : new CraftRecipeOptionalStackRequestAction(0, $nameIndex),
			new CraftingConsumeInputStackRequestAction($input->getCount(), $inputSlot)
		];
		if($repair){
			$actions[] = new CraftingConsumeInputStackRequestAction(2, $materialSlot);
		}
		$actions[] = new TakeStackRequestAction($input->getCount(), $createdSlot, $destinationSlot);
		$request = new ItemStackRequest($requestId, $actions, $hasFilterText ? ["Érodia"] : [], 0);
		if($nameIndex === 1){
			$this->expectException(ItemStackRequestProcessException::class);
			$this->expectExceptionMessage("Missing anvil name");
		}
		$transaction = (new ItemStackRequestExecutor($source, $manager, $request))->generateInventoryTransaction();
		self::assertInstanceOf(AnvilTransaction::class, $transaction);
		$transaction->execute();

		self::assertTrue($anvil->isSlotEmpty(AnvilInventory::SLOT_INPUT));
		self::assertSame($repair ? 2 : 1, $transaction->getLevelCost());
		self::assertSame($repair ? 8 : 9, $xp->getXpLevel());
		if($repair){
			self::assertSame(2, $anvil->getItem(AnvilInventory::SLOT_MATERIAL)->getCount());
			self::assertTrue(self::withRepairCost(VanillaItems::IRON_SWORD(), 1)->equalsExact($destination->getItem(0)));
		}else{
			self::assertTrue(VanillaItems::BOOK()->setCount(16)->setCustomName("Érodia")->equalsExact($destination->getItem(0)));
		}
	}

	/** @return iterable<string, array{?int}> */
	public static function invalidConsumption() : iterable{
		yield "missing material change" => [null];
		yield "too little material" => [1];
		yield "too much material" => [3];
	}

	#[DataProvider("invalidConsumption")]
	public function testRejectsWrongMaterialConsumption(?int $materialsSpent) : void{
		$input = VanillaItems::IRON_SWORD()->setDamage(95);
		$material = VanillaItems::IRON_INGOT()->setCount(4);
		[$anvil, $source, $xp, $destination] = self::createFixture($input, $material, 10);
		$transaction = new AnvilTransaction($source, $anvil, null);
		$transaction->addAction(new SlotChangeAction($anvil, AnvilInventory::SLOT_INPUT, $input, VanillaItems::AIR()));
		if($materialsSpent !== null){
			$transaction->addAction(new SlotChangeAction($anvil, AnvilInventory::SLOT_MATERIAL, $material, (clone $material)->setCount(4 - $materialsSpent)));
		}
		$result = self::withRepairCost(VanillaItems::IRON_SWORD(), 1);
		$transaction->addAction(new SlotChangeAction($destination, 0, VanillaItems::AIR(), $result));
		try{
			$transaction->execute();
			self::fail("Invalid inventory actions were executed");
		}catch(TransactionValidationException){
			self::assertFalse($transaction->hasExecuted());
			self::assertSame(10, $xp->getXpLevel());
			self::assertTrue($input->equalsExact($anvil->getItem(AnvilInventory::SLOT_INPUT)));
			self::assertTrue($material->equalsExact($anvil->getItem(AnvilInventory::SLOT_MATERIAL)));
			self::assertTrue($destination->isSlotEmpty(0));
		}
	}

	/** @return iterable<string, array{int, string}> */
	public static function invalidResults() : iterable{
		yield "smaller stack" => [15, "New name"];
		yield "larger stack" => [17, "New name"];
		yield "different name" => [16, "Wrong name"];
	}

	#[DataProvider("invalidResults")]
	public function testRejectsAnyResultOtherThanTheServerCalculatedStack(int $count, string $name) : void{
		$input = VanillaItems::BOOK()->setCount(16);
		[$anvil, $source, $xp, $destination] = self::createFixture($input, VanillaItems::AIR(), 10);
		$transaction = new AnvilTransaction($source, $anvil, "New name");
		$transaction->addAction(new SlotChangeAction($anvil, AnvilInventory::SLOT_INPUT, $input, VanillaItems::AIR()));
		$transaction->addAction(new SlotChangeAction($destination, 0, VanillaItems::AIR(), VanillaItems::BOOK()->setCount($count)->setCustomName($name)));
		try{
			$transaction->execute();
			self::fail("A result that differs from the server calculation was accepted");
		}catch(TransactionValidationException $e){
			self::assertStringContainsString("does not deliver exactly the workstation result", $e->getMessage());
			self::assertFalse($transaction->hasExecuted());
			self::assertSame(10, $xp->getXpLevel());
			self::assertTrue($input->equalsExact($anvil->getItem(AnvilInventory::SLOT_INPUT)));
			self::assertTrue($destination->isSlotEmpty(0));
		}
	}
}
