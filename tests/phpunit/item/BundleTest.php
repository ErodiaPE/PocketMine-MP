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

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\inventory\ChestInventory;
use pocketmine\block\inventory\DoubleChestInventory;
use pocketmine\block\inventory\EnderChestInventory;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\BundleDyeRecipe;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\PlayerCraftingInventory;
use pocketmine\inventory\PlayerCursorInventory;
use pocketmine\inventory\PlayerEnderInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\inventory\transaction\BundleTransaction;
use pocketmine\inventory\transaction\CraftingTransaction;
use pocketmine\inventory\transaction\TransactionCancelledException;
use pocketmine\inventory\transaction\TransactionValidationException;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\cache\CraftingDataCache;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\handler\ItemStackRequestExecutor;
use pocketmine\network\mcpe\handler\ItemStackRequestProcessException;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\InventoryContentPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeAutoStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use pocketmine\player\Player;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Position;

final class BundleTest extends TestCase{
	use PlayerStubTrait;

	public function testTransfersThroughWrappedChestsCommitBeforeNotifications() : void{
		$player = self::createPlayerStub();
		$pos = new Position(0, 0, 0, null);
		$double = new DoubleChestInventory(new ChestInventory($pos), new ChestInventory($pos));
		$ender = new EnderChestInventory($pos, new PlayerEnderInventory($player));
		$apple = VanillaItems::APPLE();
		$empty = VanillaItems::BUNDLE();
		$full = clone $empty;
		$full->addItem($apple);
		foreach([0, 53] as $slot){
			$double->setItem($slot, $apple);
			$ender->setItem(0, $empty);
			$notified = false;
			$listener = new CallbackInventoryListener(static function() use (&$notified, $ender, $full) : void{
				self::assertTrue($ender->getItem(0)->equalsExact($full));
				$notified = true;
			}, null);
			$double->getListeners()->add($listener);
			(new BundleTransaction($player, [
				new SlotChangeAction($double, $slot, $apple, VanillaItems::AIR()),
				new SlotChangeAction($ender, 0, $empty, $full)
			]))->execute();
			$double->getListeners()->remove($listener);
			self::assertTrue($notified);
			self::assertTrue($double->isSlotEmpty($slot));
			self::assertTrue($ender->getEnderInventory()->getItem(0)->equalsExact($full));
		}
	}

	public function testCapacityAndRoundTrip() : void{
		$bundle = VanillaItems::BLUE_BUNDLE()->setCustomName("Tools");
		$nested = VanillaItems::PINK_BUNDLE();
		$nested->addItem(VanillaItems::DIAMOND()->setCount(5));
		self::assertSame(1, $bundle->addItem($nested));
		self::assertSame(0, $bundle->addItem(VanillaBlocks::SHULKER_BOX()->asItem()));
		self::assertSame(0, $bundle->addItem(VanillaItems::DIAMOND_SWORD()));
		self::assertSame(13, $bundle->addItem(VanillaItems::ENDER_PEARL()->setCount(16)));
		self::assertSame(3, $bundle->addItem(VanillaItems::APPLE()->setCount(12)->setCustomName("Spare")));
		self::assertSame(64, $bundle->getContentsWeight());
		self::assertSame(0, $bundle->addItem(VanillaItems::APPLE()));

		$nbt = $bundle->getNamedTag()->setInt(Bundle::TAG_DYNAMIC_ID, 999);
		$bundle->setNamedTag($nbt);
		$loaded = Item::nbtDeserialize($bundle->nbtSerialize());
		self::assertInstanceOf(Bundle::class, $loaded);
		self::assertSame(DyeColor::BLUE, $loaded->getColor());
		self::assertNull($loaded->getNamedTag()->getTag(Bundle::TAG_DYNAMIC_ID));
		self::assertTrue($loaded->equalsExact($bundle));

		$clone = clone $loaded;
		self::assertNull($clone->removeItem(0, 2));
		self::assertTrue($clone->removeItem(0, 1)?->equalsExact($nested));
		self::assertSame(55, $clone->getContentsWeight());
		self::assertSame(64, $loaded->getContentsWeight());
		self::assertSame("Spare", $clone->getContents()[1]->getCustomName());
	}

	/**
	 * @return array{Player, PlayerInventory, InventoryManager, InventoryContentPacket}
	 */
	private function fixture(Bundle $bundle, ?CraftingManager $craftingManager = null) : array{
		$player = self::createPlayerStub();
		$inventory = new PlayerInventory($player);
		$inventory->setItem(0, $bundle);
		$inventory->setItem(1, VanillaItems::APPLE()->setCount(23));
		$player->method("getInventory")->willReturn($inventory);
		$player->method("getArmorInventory")->willReturn(new ArmorInventory($player));
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));
		if($craftingManager !== null){
			$server->method("getCraftingManager")->willReturn($craftingManager);
		}
		$player->method("getServer")->willReturn($server);
		$player->method("getOffHandInventory")->willReturn(new PlayerOffHandInventory($player));
		$player->method("getCursorInventory")->willReturn(new PlayerCursorInventory($player));
		$player->method("getCraftingGrid")->willReturn(new PlayerCraftingInventory($player));

		$session = self::createStub(NetworkSession::class);
		$session->method("getTypeConverter")->willReturn(TypeConverter::getInstance());
		$session->method("getLogger")->willReturn(new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		$packet = null;
		$session->method("sendDataPacket")->willReturnCallback(static function(ClientboundPacket $sent) use (&$packet) : bool{
			if($sent instanceof InventoryContentPacket && $sent->windowId === ContainerIds::CONTAINER_ID_REGISTRY){
				$packet = $sent;
			}
			return true;
		});
		$manager = new InventoryManager($player, $session);
		$inventory->getListeners()->add(new CallbackInventoryListener(
			static function(Inventory $inventory, int $slot, Item $oldItem) use ($manager) : void{
				$manager->onSlotChange($inventory, $slot);
			},
			null
		));
		$manager->syncAll();
		self::assertInstanceOf(InventoryContentPacket::class, $packet);
		self::assertCount(Bundle::MAX_SLOTS, $packet->items);
		return [$player, $inventory, $manager, $packet];
	}

	private function place(Player $player, PlayerInventory $inventory, InventoryManager $manager, InventoryContentPacket $packet, int $count, bool $twice = false) : ItemStackRequestExecutor{
		$itemId = $manager->getItemStackInfo($inventory, 1)?->getStackId();
		self::assertNotNull($itemId);
		$action = new PlaceStackRequestAction($count,
			new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), 1, $itemId),
			new ItemStackRequestSlotInfo($packet->containerName, 1, 0)
		);
		$request = new ItemStackRequest(-1, $twice ? [$action, $action] : [$action], [], 0);
		$buffer = new ByteBufferWriter();
		$request->write($buffer);
		return new ItemStackRequestExecutor($player, $manager, ItemStackRequest::read(new ByteBufferReader($buffer->getData())));
	}

	public function testProtocolInsertionConservesItemsAndRejectsReplay() : void{
		$bundle = VanillaItems::BUNDLE();
		$bundle->addItem(VanillaItems::DIAMOND()->setCount(50));
		[$player, $inventory, $manager, $packet] = $this->fixture($bundle);

		$netStack = $packet->storage->getItemStack();
		$netTag = TypeConverter::getInstance()->deserializeItemStackExtraData($netStack->getRawExtraData(), $netStack->getId())->getNbt();
		self::assertNotNull($netTag);
		self::assertSame($packet->containerName->getDynamicId(), $netTag->getInt(Bundle::TAG_DYNAMIC_ID));

		foreach([[14, true], [15, false]] as [$count, $twice]){
			try{
				$this->place($player, $inventory, $manager, $packet, $count, $twice)->generateInventoryTransaction();
				self::fail("A duplicate transfer or oversized insertion was accepted");
			}catch(ItemStackRequestProcessException){
				self::assertSame(23, $inventory->getItem(1)->getCount());
				self::assertTrue($bundle->equalsExact($inventory->getItem(0)));
			}
		}

		$executor = $this->place($player, $inventory, $manager, $packet, 14);
		$tx = $executor->generateInventoryTransaction();
		self::assertNotNull($tx);
		$tx->execute();
		$filled = $inventory->getItem(0);
		self::assertInstanceOf(Bundle::class, $filled);
		self::assertSame(64, $filled->getContentsWeight());
		self::assertSame(9, $inventory->getItem(1)->getCount());

		try{
			$tx->execute();
			self::fail("Executed the transaction twice");
		}catch(TransactionValidationException){
			self::assertTrue($filled->equalsExact($inventory->getItem(0)));
		}
		$this->expectException(ItemStackRequestProcessException::class);
		$executor->generateInventoryTransaction();
	}

	public function testProtocolExtractionCancellationAndRetry() : void{
		$bundle = VanillaItems::RED_BUNDLE();
		$bundle->addItem(VanillaItems::APPLE()->setCount(30));
		[$player, $inventory, $manager, $packet] = $this->fixture($bundle);
		$itemId = $manager->getItemStackInfo($inventory, 1)?->getStackId();
		self::assertNotNull($itemId);
		$request = new ItemStackRequest(-3, [new TakeStackRequestAction(30,
			new ItemStackRequestSlotInfo($packet->containerName, 0, $packet->items[0]->getStackId()),
			new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), 1, $itemId)
		)], [], 0);
		$tx = (new ItemStackRequestExecutor($player, $manager, $request))->generateInventoryTransaction();
		self::assertNotNull($tx);

		$listener = new RegisteredListener(
			static function(InventoryTransactionEvent $event) : void{ $event->cancel(); },
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("bundle test")
		);
		$handlers = HandlerListManager::global()->getListFor(InventoryTransactionEvent::class);
		$handlers->register($listener);
		try{
			$tx->execute();
			self::fail("The cancellation was ignored");
		}catch(TransactionCancelledException){
			self::assertTrue($bundle->equalsExact($inventory->getItem(0)));
			self::assertSame(23, $inventory->getItem(1)->getCount());
		}finally{
			$handlers->unregister($listener);
		}

		$retry = (new ItemStackRequestExecutor($player, $manager, $request))->generateInventoryTransaction();
		self::assertNotNull($retry);
		$retry->execute();
		$empty = $inventory->getItem(0);
		self::assertInstanceOf(Bundle::class, $empty);
		self::assertSame([], $empty->getContents());
		self::assertSame(DyeColor::RED, $empty->getColor());
		self::assertSame(53, $inventory->getItem(1)->getCount());
	}

	public function testDyeUsesContentsAndMetadataOfTheConsumedBundle() : void{
		$player = self::createPlayerStub();
		$inventory = new SimpleInventory(3);
		$bundle = VanillaItems::BUNDLE()->setCustomName("Keep");
		$bundle->addItem(VanillaItems::DIAMOND()->setCount(26));
		$dye = VanillaItems::DYE()->setColor(DyeColor::BLUE);
		$output = VanillaItems::BLUE_BUNDLE();
		$recipe = new BundleDyeRecipe(VanillaItems::BUNDLE(), $dye, $output);
		$inventory->setItem(0, $bundle);
		$inventory->setItem(1, $dye);
		$air = VanillaItems::AIR();
		$inputs = [
			new SlotChangeAction($inventory, 0, $bundle, $air),
			new SlotChangeAction($inventory, 1, $dye, $air),
		];

		$lossy = new CraftingTransaction($player, new CraftingManager(), [...$inputs, new SlotChangeAction($inventory, 2, $air, $output)], $recipe, 1);
		try{
			$lossy->execute();
			self::fail("The recipe accepted a replacement bundle without the original contents");
		}catch(TransactionValidationException){
			self::assertTrue($bundle->equalsExact($inventory->getItem(0)));
		}

		$result = $recipe->getResultForInputs([$bundle, $dye]);
		self::assertNotNull($result);
		$tx = new CraftingTransaction($player, new CraftingManager(), [...$inputs, new SlotChangeAction($inventory, 2, $air, $result)], $recipe, 1);
		$tx->execute();
		$dyed = $inventory->getItem(2);
		self::assertInstanceOf(Bundle::class, $dyed);
		self::assertSame(DyeColor::BLUE, $dyed->getColor());
		self::assertSame("Keep", $dyed->getCustomName());
		self::assertSame(26, $dyed->getContentsWeight());
		self::assertSame(1, $dyed->getCount());
		self::assertTrue($inventory->isSlotEmpty(0));
		self::assertTrue($inventory->isSlotEmpty(1));
	}

	public function testUsingBundleCommitsOnlyOnceAfterDropEvent() : void{
		$bundle = VanillaItems::YELLOW_BUNDLE();
		$apple = VanillaItems::APPLE()->setCount(9);
		$bundle->addItem($apple);
		$player = self::createPlayerStub();
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$inventory = new PlayerInventory($player);
		$inventory->setItemInHand($bundle);
		$player->method("getInventory")->willReturn($inventory);
		$drops = [];
		$player->method("dropItem")->willReturnCallback(static function(Item $item) use (&$drops) : void{
			$drops[] = $item;
		});
		$listener = new RegisteredListener(
			static function(PlayerDropItemEvent $event) : void{ $event->cancel(); },
			EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("bundle drop test")
		);
		$handlers = HandlerListManager::global()->getListFor(PlayerDropItemEvent::class);
		$handlers->register($listener);
		$direction = new Vector3(1, 0, 0);
		$returned = [];
		try{
			self::assertSame(ItemUseResult::FAIL, $bundle->onClickAir($player, $direction, $returned));
			self::assertTrue($inventory->getItemInHand()->equalsExact($bundle));
			self::assertSame([], $drops);
		}finally{
			$handlers->unregister($listener);
		}
		self::assertSame(ItemUseResult::SUCCESS, $bundle->onClickAir($player, $direction, $returned));
		self::assertSame(ItemUseResult::FAIL, $bundle->onClickAir($player, $direction, $returned));
		$held = $inventory->getItemInHand();
		self::assertInstanceOf(Bundle::class, $held);
		self::assertSame([], $held->getContents());
		self::assertCount(1, $drops);
		self::assertTrue($drops[0]->equalsExact($apple));
	}

	public function testRegisteredDyeRecipeWorksFromBedrockRecipeBook() : void{
		$recipes = CraftingManagerFromDataHelper::make(BedrockDataFiles::RECIPES);
		$bundle = VanillaItems::WHITE_BUNDLE();
		$bundle->addItem(VanillaItems::DIAMOND()->setCount(9));
		$dye = VanillaItems::DYE()->setColor(DyeColor::RED);
		[$player, $inventory, $manager] = $this->fixture($bundle, $recipes);
		$inventory->setItem(1, $dye);

		$recipeId = null;
		foreach($recipes->getCraftingRecipeIndex() as $index => $recipe){
			if($recipe instanceof BundleDyeRecipe && $recipe->getIngredientList()[0]->accepts($bundle) && $recipe->getIngredientList()[1]->accepts($dye)){
				$recipeId = $index + CraftingDataCache::RECIPE_ID_OFFSET;
				break;
			}
		}
		self::assertNotNull($recipeId);
		$slots = [];
		foreach([0, 1, 2] as $slot){
			$info = $manager->getItemStackInfo($inventory, $slot);
			self::assertNotNull($info);
			$slots[] = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), $slot, $info->getStackId());
		}
		$request = new ItemStackRequest(-7, [
			new CraftRecipeAutoStackRequestAction($recipeId, 1, []),
			new CraftingConsumeInputStackRequestAction(1, $slots[0]),
			new CraftingConsumeInputStackRequestAction(1, $slots[1]),
			new TakeStackRequestAction(1, new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::CREATED_OUTPUT), UIInventorySlotOffset::CREATED_ITEM_OUTPUT, -7), $slots[2]),
		], [], 0);
		$transaction = (new ItemStackRequestExecutor($player, $manager, $request))->generateInventoryTransaction();
		self::assertNotNull($transaction);
		$transaction->execute();
		$result = $inventory->getItem(2);
		self::assertInstanceOf(Bundle::class, $result);
		self::assertSame(DyeColor::RED, $result->getColor());
		self::assertSame(9, $result->getContentsWeight());
		self::assertTrue($inventory->isSlotEmpty(0));
		self::assertTrue($inventory->isSlotEmpty(1));
	}
}
