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
use pocketmine\block\Block;
use pocketmine\block\inventory\GrindstoneInventory;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\GrindstoneRecipe;
use pocketmine\entity\Human;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\GrindstoneTransaction;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\handler\ItemStackRequestExecutor;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\GrindstoneStackRequestAction;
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

final class GrindstoneTest extends TestCase{
	use PlayerStubTrait;

	public function testRepairAndDisenchantWithCurse() : void{
		$first = VanillaItems::IRON_SWORD();
		$second = VanillaItems::IRON_SWORD();
		$first->setDamage(190)->setCustomName("Keep this");
		$first->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 2));
		$second->setDamage(200);
		$second->addEnchantment(new EnchantmentInstance(VanillaEnchantments::VANISHING(), 1));

		$recipe = GrindstoneRecipe::calculate($first, $second);
		self::assertNotNull($recipe);
		[$result, $experience] = $recipe;
		self::assertInstanceOf(Durable::class, $result);
		$maximum = $first->getMaxDurability();
		self::assertSame(390 - $maximum - intdiv($maximum, 20), $result->getDamage());
		self::assertSame("Keep this", $result->getCustomName());
		self::assertFalse($result->hasEnchantment(VanillaEnchantments::SHARPNESS()));
		self::assertTrue($result->hasEnchantment(VanillaEnchantments::VANISHING()));
		self::assertGreaterThan(0, $experience);
		self::assertSame(190, $first->getDamage());
		self::assertNull(GrindstoneRecipe::calculate($first, VanillaItems::DIAMOND_SWORD()));
		self::assertNull(GrindstoneRecipe::calculate($second, VanillaItems::AIR()));
	}

	public function testRepairPreservesBindingFromEitherInputWithoutExperience() : void{
		$bound = VanillaItems::IRON_HELMET();
		$bound->setDamage(100);
		$bound->addEnchantment(new EnchantmentInstance(VanillaEnchantments::BINDING(), 1));
		$vanishing = VanillaItems::IRON_HELMET();
		$vanishing->setDamage(100);
		$vanishing->addEnchantment(new EnchantmentInstance(VanillaEnchantments::VANISHING(), 1));

		foreach([[$bound, $vanishing], [$vanishing, $bound]] as [$first, $second]){
			$recipe = GrindstoneRecipe::calculate($first, $second);
			self::assertNotNull($recipe);
			[$result, $experience] = $recipe;
			self::assertTrue($result->hasEnchantment(VanillaEnchantments::BINDING()));
			self::assertTrue($result->hasEnchantment(VanillaEnchantments::VANISHING()));
			self::assertSame(0, $experience);
		}
	}

	public function testDisenchantingABookPreservesBindingWithoutCountingItForExperience() : void{
		$book = VanillaItems::ENCHANTED_BOOK();
		$binding = VanillaEnchantments::BINDING();
		$protection = VanillaEnchantments::PROTECTION();
		$book->addEnchantment(new EnchantmentInstance($binding, 1));
		$air = VanillaItems::AIR();
		self::assertNull(GrindstoneRecipe::calculate($book, $air));
		self::assertNull(GrindstoneRecipe::calculate($air, $book));

		$book->addEnchantment(new EnchantmentInstance($protection, 2));
		foreach([[$book, $air], [$air, $book]] as [$first, $second]){
			$recipe = GrindstoneRecipe::calculate($first, $second);
			self::assertNotNull($recipe);
			[$result, $experience] = $recipe;
			self::assertSame(ItemTypeIds::ENCHANTED_BOOK, $result->getTypeId());
			self::assertTrue($result->hasEnchantment($binding));
			self::assertFalse($result->hasEnchantment($protection));
			self::assertSame($protection->getMinEnchantingPower(2), $experience);
		}
	}

	public function testGrindstoneRequestCreatesServerCalculatedBook() : void{
		$world = self::createGrindstoneWorld();
		$grindstone = new GrindstoneInventory(new Position(0, 0, 0, $world));
		$input = VanillaItems::ENCHANTED_BOOK();
		$input->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 1));
		$grindstone->setItem(0, $input);
		$destination = new SimpleInventory(1);

		$player = self::createPlayerStub();
		$player->method("getCurrentWindow")->willReturn($grindstone);
		$player->method("getWorld")->willReturn($world);
		$player->method("canInteract")->willReturn(true);
		$manager = self::createStub(InventoryManager::class);
		$manager->method("locateWindowAndSlot")->willReturnMap([
			[ContainerIds::UI, 16, [$grindstone, 0]],
			[ContainerIds::INVENTORY, 0, [$destination, 0]]
		]);

		$requestId = -1;
		$inputSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::GRINDSTONE_INPUT), 16, $requestId);
		$outputSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::CREATED_OUTPUT), UIInventorySlotOffset::CREATED_ITEM_OUTPUT, $requestId);
		$destinationSlot = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), 0, $requestId);
		$request = new ItemStackRequest($requestId, [
			new GrindstoneStackRequestAction(0, -999, 1),
			new CraftingConsumeInputStackRequestAction(1, $inputSlot),
			new TakeStackRequestAction(1, $outputSlot, $destinationSlot)
		], [], 0);
		$transaction = (new ItemStackRequestExecutor($player, $manager, $request))->generateInventoryTransaction();
		self::assertInstanceOf(GrindstoneTransaction::class, $transaction);
		$transaction->execute();

		self::assertTrue($grindstone->isSlotEmpty(0));
		self::assertTrue(VanillaItems::BOOK()->equalsExact($destination->getItem(0)));
	}

	public function testClosingReturnsInputsAndDropsOverflow() : void{
		$player = self::createPlayerStub();
		$grindstone = new GrindstoneInventory(new Position(0, 0, 0, null));
		$inventory = new PlayerInventory($player);
		$first = VanillaItems::IRON_SWORD();
		$second = VanillaItems::DIAMOND_SWORD();
		$grindstone->setItem(0, $first);
		$grindstone->setItem(1, $second);
		for($slot = 1; $slot < $inventory->getSize(); ++$slot){
			$inventory->setItem($slot, VanillaItems::BOOK()->setCount(64));
		}
		(new \ReflectionProperty(Human::class, "inventory"))->setValue($player, $inventory);
		(new \ReflectionProperty(Player::class, "currentWindow"))->setValue($player, $grindstone);
		(new \ReflectionProperty(Player::class, "cursorInventory"))->setValue($player, new PlayerCursorInventory($player));
		(new \ReflectionProperty(Player::class, "craftingGrid"))->setValue($player, new PlayerCraftingInventory($player));
		$drops = [];
		$player->method("dropItem")->willReturnCallback(static function(Item $item) use (&$drops, $grindstone, $inventory, $first) : void{
			self::assertSame([], $grindstone->getContents());
			self::assertTrue($first->equalsExact($inventory->getItem(0)));
			$drops[] = $item;
		});

		(new \ReflectionMethod(Player::class, "doCloseInventory"))->invoke($player);

		self::assertTrue($first->equalsExact($inventory->getItem(0)));
		self::assertCount(1, $drops);
		self::assertTrue($second->equalsExact($drops[0]));
		self::assertSame([], $grindstone->getContents());
	}

	public function testRepairCannotConsumeOnlyOneInput() : void{
		$world = self::createGrindstoneWorld();
		$grindstone = new GrindstoneInventory(new Position(0, 0, 0, $world));
		$input = VanillaItems::IRON_SWORD();
		$grindstone->setItem(0, $input);
		$grindstone->setItem(1, $input);
		$player = self::createPlayerStub();
		$player->method("getCurrentWindow")->willReturn($grindstone);
		$player->method("getWorld")->willReturn($world);
		$player->method("canInteract")->willReturn(true);
		$transaction = new GrindstoneTransaction($player, $grindstone);
		$transaction->addAction(new SlotChangeAction($grindstone, 0, $input, VanillaItems::AIR()));
		$transaction->addAction(new SlotChangeAction(new SimpleInventory(1), 0, VanillaItems::AIR(), $input));
		$this->expectException(TransactionValidationException::class);
		$transaction->validate();
	}

	private static function createGrindstoneWorld() : World&Stub{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getBlock")->willReturn(VanillaBlocks::GRINDSTONE());
		return $world;
	}

	/** @return array<string, array{bool, bool}> */
	public static function unavailableGrindstoneProvider() : array{
		return [
			"removed before the event" => [true, false],
			"removed during the event" => [true, true],
			"out of range before the event" => [false, false],
			"out of range during the event" => [false, true]
		];
	}

	#[DataProvider("unavailableGrindstoneProvider")]
	public function testUnavailableGrindstoneLeavesItemsAndExperienceUntouched(bool $removeBlock, bool $duringEvent) : void{
		$available = $duringEvent;
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getBlock")->willReturnCallback(static function() use (&$available, $removeBlock) : Block{
			return !$available && $removeBlock ? VanillaBlocks::AIR() : VanillaBlocks::GRINDSTONE();
		});
		$world->expects(self::never())->method("dropExperience");

		$grindstone = new GrindstoneInventory(new Position(0, 0, 0, $world));
		$input = VanillaItems::ENCHANTED_BOOK();
		$input->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 1));
		$grindstone->setItem(0, $input);
		$destination = new SimpleInventory(1);

		$player = self::createPlayerStub();
		$player->method("getCurrentWindow")->willReturn($grindstone);
		$player->method("getWorld")->willReturn($world);
		$player->method("hasFiniteResources")->willReturn(true);
		$player->method("canInteract")->willReturnCallback(static function() use (&$available, $removeBlock) : bool{
			return $available || $removeBlock;
		});

		$transaction = new GrindstoneTransaction($player, $grindstone);
		$transaction->addAction(new SlotChangeAction($grindstone, 0, $input, VanillaItems::AIR()));
		$transaction->addAction(new SlotChangeAction($destination, 0, VanillaItems::AIR(), VanillaItems::BOOK()));
		$eventCalled = false;
		$listener = new RegisteredListener(
			static function(InventoryTransactionEvent $event) use (&$available, &$eventCalled, $transaction) : void{
				if($event->getTransaction() === $transaction){
					$eventCalled = true;
					$available = false;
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
			self::fail("A transaction can only run at an available grindstone");
		}catch(TransactionValidationException $e){
			self::assertStringContainsString($removeBlock ? "no longer available" : "outside interaction range", $e->getMessage());
		}finally{
			$handlers->unregister($listener);
		}

		self::assertSame($duringEvent, $eventCalled);
		self::assertFalse($transaction->hasExecuted());
		self::assertTrue($input->equalsExact($grindstone->getItem(0)));
		self::assertTrue($destination->isSlotEmpty(0));
	}
}
