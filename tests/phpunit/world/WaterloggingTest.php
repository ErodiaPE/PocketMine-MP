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

namespace pocketmine\world;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerBucketEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\Hand;
use pocketmine\item\FlintSteel;
use pocketmine\item\ItemUseResult;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\ReversePriorityQueue;
use pocketmine\world\format\Chunk;
use function ksort;

final class WaterloggingTest extends TestCase{
	use PlayerStubTrait;

	private const X = 2;
	private const Y = 64;
	private const Z = 3;

	private World $world;

	protected function setUp() : void{
		Timings::init();
		$this->world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$updates = new ReversePriorityQueue();
		$updates->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
		foreach([
			"folderName" => "waterlogging-test",
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"chunks" => [World::chunkHash(0, 0) => new Chunk([], true)],
			"dimension" => Dimension::OVERWORLD,
			"minY" => Dimension::OVERWORLD->getMinY(),
			"maxY" => Dimension::OVERWORLD->getMaxY(),
			"server" => self::createStub(Server::class),
			"scheduledBlockUpdateQueue" => $updates,
			"neighbourBlockUpdateQueue" => new \SplQueue(),
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($this->world, $value);
		}
		$this->world->timings = new WorldTimings($this->world);
	}

	/** @return iterable<string, array{Water}> */
	public static function waterStates() : iterable{
		yield "source" => [VanillaBlocks::WATER()->setStill()];
		yield "bucket source" => [VanillaBlocks::WATER()];
	}

	#[DataProvider("waterStates")]
	public function testPlacingAndBreakingSlabPreservesWater(Water $water) : void{
		$position = new Vector3(self::X, self::Y, self::Z);
		$support = $position->down();
		$slab = VanillaBlocks::OAK_SLAB();
		$this->world->setBlock($support, VanillaBlocks::STONE());
		$this->world->setBlock($position, $water);
		self::assertNull($this->world->getWaterloggingAt(self::X, self::Y, self::Z));
		self::assertSame($water->getStateId(), $this->world->getBlock($position)->getWater()?->getStateId());

		$item = $slab->asItem();
		self::assertTrue($this->world->useItemOn($support, $item, Facing::UP));
		self::assertSame($slab->getStateId(), $this->world->getBlock($position)->getStateId());
		self::assertSame($water->getStateId(), $this->world->getBlock($position)->getWater()?->getStateId());

		$slab->setSlabType(SlabType::TOP);
		$this->world->setBlockAt(self::X, self::Y, self::Z, $slab);
		self::assertSame($slab->getStateId(), $this->world->getBlock($position)->getStateId());
		self::assertSame($water->getStateId(), $this->world->getWaterloggingAt(self::X, self::Y, self::Z)?->getStateId());

		self::assertTrue($this->world->getBlock($position)->onBreak(VanillaItems::AIR()));
		self::assertSame($water->getStateId(), $this->world->getBlock($position)->getStateId());
		self::assertNull($this->world->getWaterloggingAt(self::X, self::Y, self::Z));
	}

	public function testCurrentFlowsThroughEndRodAndRecedesWithoutRemovingIt() : void{
		$source = new Vector3(8, 64, 8);
		$rod = $source->east();
		$this->world->setBlock($source, VanillaBlocks::WATER());
		$this->world->setBlock($source, VanillaBlocks::OAK_SLAB());
		$this->world->setBlock($rod, VanillaBlocks::END_ROD());
		$this->world->getBlock($source)->getWater()?->onScheduledUpdate();
		self::assertSame(VanillaBlocks::AIR()->getStateId(), $this->world->getBlock($source->down())->getStateId());
		$current = $this->world->getBlock($rod)->getWater();
		self::assertNotNull($current);
		self::assertSame(1, $current->getDecay());
		$current->onScheduledUpdate();
		self::assertTrue($this->world->getBlock($rod->down())->getWater()?->isFalling());
		self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, null));
		$current->onScheduledUpdate();
		self::assertNull($this->world->getBlock($rod)->getWater());
		self::assertSame(VanillaBlocks::END_ROD()->getStateId(), $this->world->getBlock($rod)->getStateId());
	}

	public function testSourceOnlyBlocksDisplaceCurrentsAndBlockFlowThroughFullFaces() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::WATER()->setDecay(2));
		$this->world->setBlock($pos, VanillaBlocks::OAK_SLAB());
		self::assertNull($this->world->getBlock($pos)->getWater());
		self::assertFalse($this->world->setWaterloggingAt(8, 64, 8, VanillaBlocks::WATER()->setFalling(true)));
		$this->world->setBlock($pos, VanillaBlocks::OAK_STAIRS()->setFacing(Facing::EAST));
		self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, VanillaBlocks::WATER()));
		$this->world->getBlock($pos)->getWater()?->onScheduledUpdate();
		self::assertNull($this->world->getBlock($pos->east())->getWater());
		self::assertNull($this->world->getBlock($pos->down())->getWater());
		self::assertSame(1, $this->world->getBlock($pos->west())->getWater()?->getDecay());
	}

	public function testAquaticBucketsOnlyPlaceWaterAndReturnOneEmptyBucket() : void{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::STONE());
		foreach([VanillaItems::AXOLOTL_BUCKET(), VanillaItems::COD_BUCKET(), VanillaItems::SALMON_BUCKET(), VanillaItems::PUFFERFISH_BUCKET(), VanillaItems::TADPOLE_BUCKET(), VanillaItems::TROPICAL_FISH_BUCKET()] as $bucket){
			$returned = [];
			self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player, returnedItems: $returned));
			self::assertTrue($this->world->getBlock($pos->up())->getWater()?->isSource());
			self::assertTrue($bucket->isNull());
			self::assertCount(1, $returned);
			self::assertTrue($returned[0]->equalsExact(VanillaItems::BUCKET()));
			self::assertSame([], $this->world->getEntities());
			$this->world->setBlock($pos->up(), VanillaBlocks::AIR());
		}
		$dry = VanillaItems::SULFUR_CUBE_BUCKET();
		self::assertFalse($this->world->useItemOn($pos, $dry, Facing::UP, player: $player));
		self::assertNull($this->world->getBlock($pos->up())->getWater());
	}

	public function testCreativeFishBucketWaterlogsWithoutGivingEmptyBuckets() : void{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$player->method("isCreative")->willReturn(true);
		$player->method("isSneakPressed")->willReturn(true);
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::OAK_TRAPDOOR());
		$bucket = VanillaItems::COD_BUCKET();
		$returned = [];
		self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player, returnedItems: $returned));
		self::assertTrue($this->world->getBlock($pos)->getWater()?->isSource());
		self::assertTrue($bucket->equalsExact(VanillaItems::COD_BUCKET()));
		self::assertSame([], $returned);
	}

	public function testSneakingBypassesTrapdoorInteractionForBothBuckets() : void{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$player->method("isSneakPressed")->willReturn(true);
		$pos = new Vector3(8, 64, 8);
		$trapdoor = VanillaBlocks::OAK_TRAPDOOR();
		$this->world->setBlock($pos, $trapdoor);
		$bucket = VanillaItems::WATER_BUCKET();
		self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player));
		self::assertTrue($this->world->getBlock($pos)->getWater()?->isSource());
		$bucket = VanillaItems::BUCKET();
		self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player));
		self::assertNull($this->world->getBlock($pos)->getWater());
		self::assertSame($trapdoor->getStateId(), $this->world->getBlock($pos)->getStateId());
	}

	public function testBucketsValidateTheClickedCellAtWorldAndChunkBoundaries() : void{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$pos = new Vector3(15, $this->world->getMaxY() - 1, 8);
		$this->world->setBlock($pos, VanillaBlocks::OAK_SLAB());
		$bucket = VanillaItems::WATER_BUCKET();
		self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player));
		self::assertTrue($this->world->getBlock($pos)->getWater()?->isSource());

		$bucket = VanillaItems::WATER_BUCKET();
		self::assertFalse($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player));
		$bucket = VanillaItems::BUCKET();
		self::assertTrue($this->world->useItemOn($pos, $bucket, Facing::EAST, player: $player));
		self::assertNull($this->world->getBlock($pos)->getWater());
		$this->world->lockChunk(0, 0, $lock = new ChunkLockId());
		$bucket = VanillaItems::WATER_BUCKET();
		self::assertFalse($this->world->useItemOn($pos, $bucket, Facing::UP, player: $player));
		self::assertTrue($this->world->unlockChunk(0, 0, $lock));
	}

	public function testPlacementIntoWaterDiffersFromFillingAnExistingBlock() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos->down(), VanillaBlocks::STONE());
		$this->world->setBlock($pos, VanillaBlocks::WATER());
		$item = VanillaBlocks::CANDLE()->asItem();
		self::assertFalse($this->world->useItemOn($pos->down(), $item, Facing::UP));
		self::assertSame(1, $item->getCount());
		self::assertInstanceOf(Water::class, $this->world->getBlock($pos));

		foreach([VanillaBlocks::KELP(), VanillaBlocks::SEAGRASS(), VanillaBlocks::SEA_PICKLE(), VanillaBlocks::CORAL_FAN()] as $plant){
			$this->world->setBlock($pos, VanillaBlocks::WATER()->setDecay(2));
			$item = $plant->asItem();
			self::assertFalse($this->world->useItemOn($pos->down(), $item, Facing::UP), $plant->getName());
			$this->world->setBlock($pos, VanillaBlocks::WATER()->setFalling(true));
			self::assertTrue($this->world->useItemOn($pos->down(), $item, Facing::UP), $plant->getName());
			$placed = $this->world->getBlock($pos);
			self::assertTrue($placed->hasSameTypeId($plant));
			self::assertTrue($placed->getWater()?->isSource());
		}
		foreach([false, true] as $dead){
			$this->world->setBlock($pos, VanillaBlocks::WATER());
			$fan = VanillaBlocks::CORAL_FAN()->setDead($dead);
			$item = $fan->asItem();
			self::assertTrue($this->world->useItemOn($pos->down(), $item, Facing::UP));
			self::assertSame($fan->getStateId(), $this->world->getBlock($pos)->getStateId());
		}
	}

	public function testWetCandlesCannotConsumeIgnitionItems() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::WATER());
		foreach([VanillaBlocks::CANDLE(), VanillaBlocks::CAKE_WITH_CANDLE()] as $candle){
			$this->world->setBlock($pos, $candle->setLit());
			$charge = VanillaItems::FIRE_CHARGE();
			$flint = VanillaItems::FLINT_AND_STEEL();
			self::assertTrue($this->world->useItemOn($pos, $charge, Facing::UP));
			self::assertTrue($this->world->useItemOn($pos, $flint, Facing::UP));
			self::assertSame(1, $charge->getCount());
			self::assertInstanceOf(FlintSteel::class, $flint);
			self::assertSame(0, $flint->getDamage());
			self::assertSame(0, $this->world->getBlock($pos)->getLightLevel());
		}
	}

	public function testWaterloggedHostsWithOpenFlowInBedrock() : void{
		$pos = new Vector3(8, 64, 8);
		foreach([VanillaBlocks::OAK_LEAVES(), VanillaBlocks::MANGROVE_ROOTS(), VanillaBlocks::OAK_TRAPDOOR(), VanillaBlocks::OAK_DOOR()] as $host){
			$this->world->setBlock($pos, VanillaBlocks::WATER());
			$this->world->setBlock($pos, $host);
			$water = $this->world->getBlock($pos)->getWater();
			self::assertNotNull($water);
			$water->onScheduledUpdate();
			foreach([...Facing::HORIZONTAL, Facing::DOWN] as $face){
				$side = $pos->getSide($face);
				self::assertNotNull($this->world->getBlock($side)->getWater(), $host->getName());
				$this->world->setBlock($side, VanillaBlocks::AIR());
			}
		}
	}

	public function testFallingLiquidAboveSourceDoesNotSpreadSideways() : void{
		$pos = new Vector3(8, 64, 8);
		foreach([VanillaBlocks::WATER(), VanillaBlocks::LAVA()] as $liquid){
			$this->world->setBlock($pos->up(), $liquid);
			$this->world->setBlock($pos->down(), $liquid);
			$this->world->setBlock($pos, $liquid->setFalling(true));
			$this->world->getBlock($pos)->onScheduledUpdate();
			foreach(Facing::HORIZONTAL as $face){
				self::assertSame(VanillaBlocks::AIR()->getStateId(), $this->world->getBlock($pos->getSide($face))->getStateId());
			}
		}
	}

	public function testBedrockBlocksDistinguishSourcesFromIncomingWater() : void{
		$pos = new Vector3(8, 64, 8);
		foreach([VanillaBlocks::OAK_BUTTON(), VanillaBlocks::STONE_BUTTON(), VanillaBlocks::CAKE(), VanillaBlocks::BARRIER(), VanillaBlocks::HANGING_ROOTS()] as $host){
			$this->world->setBlock($pos, $host);
			$this->world->setBlock($pos->up(), VanillaBlocks::WATER());
			$this->world->getBlock($pos->up())->onScheduledUpdate();
			self::assertSame($host->getStateId(), $this->world->getBlock($pos)->getStateId());
			self::assertNull($this->world->getBlock($pos)->getWater());
			self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, VanillaBlocks::WATER()));
			self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, null));
		}
		$this->world->setBlock($pos, VanillaBlocks::REDSTONE_REPEATER());
		$this->world->getBlock($pos->up())->onScheduledUpdate();
		self::assertTrue($this->world->getBlock($pos)->getWater()?->isFalling());
		self::assertSame(VanillaBlocks::REDSTONE_REPEATER()->getTypeId(), $this->world->getBlock($pos)->getTypeId());
	}

	public function testSolidReplacementClearsWaterOnClientAndServer() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::WATER());
		$this->world->setBlock($pos, VanillaBlocks::OAK_FENCE());
		self::assertFalse($this->world->getBlock($pos)->isFlammable());
		$this->world->setBlock($pos, VanillaBlocks::STONE());
		self::assertNull($this->world->getBlock($pos)->getWater());
		self::assertFalse($this->world->setWaterloggingAt(8, 64, 8, VanillaBlocks::WATER()));
		self::assertSame(
			TypeConverter::getInstance()->getBlockTranslator()->internalIdToNetworkId(VanillaBlocks::AIR()->getStateId()),
			$this->getUpdatedBlockIds($pos)[UpdateBlockPacket::DATA_LAYER_LIQUID]
		);
	}

	public function testWaterChangesLightEmittingBlocks() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::WATER());
		$this->world->setBlock($pos, VanillaBlocks::CANDLE()->setLit());
		self::assertSame(0, $this->world->getBlock($pos)->getLightLevel());
		$this->world->setBlock($pos, VanillaBlocks::SEA_PICKLE()->setCount(4));
		self::assertSame(15, $this->world->getBlock($pos)->getLightLevel());
		self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, null));
		self::assertSame(0, $this->world->getBlock($pos)->getLightLevel());
	}

	public function testFlowingWaterCannotBeCollectedWithABucket() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::END_ROD());
		self::assertTrue($this->world->setWaterloggingAt(8, 64, 8, VanillaBlocks::WATER()->setDecay(2)));
		$rod = $this->world->getBlock($pos);
		$player = self::createPlayerStub();
		$bucket = VanillaItems::BUCKET();
		$returned = [];
		self::assertSame(ItemUseResult::NONE, $bucket->onInteractBlock($player, $rod->getSide(Facing::UP), $rod, Facing::UP, Vector3::zero(), $returned));
		self::assertSame([], $returned);
		self::assertSame(2, $rod->getWater()?->getDecay());
	}

	public function testDoubleSlabClearsWater() : void{
		$slab = VanillaBlocks::OAK_SLAB();
		$this->world->setBlockAt(self::X, self::Y, self::Z, $slab);
		self::assertTrue($this->world->setWaterloggingAt(self::X, self::Y, self::Z, VanillaBlocks::WATER()));

		$position = new Vector3(self::X, self::Y, self::Z);
		$item = $slab->asItem();
		self::assertTrue($this->world->useItemOn($position, $item, Facing::UP, new Vector3(0.5, 0.75, 0.5)));
		self::assertSame($slab->setSlabType(SlabType::DOUBLE)->getStateId(), $this->world->getBlock($position)->getStateId());
		self::assertNull($this->world->getWaterloggingAt(self::X, self::Y, self::Z));
		self::assertFalse($this->world->setWaterloggingAt(self::X, self::Y, self::Z, VanillaBlocks::WATER()));
	}

	public function testResyncClearsPredictedWaterloggingOverOpenWater() : void{
		$pos = new Vector3(8, 64, 8);
		$this->world->setBlock($pos, VanillaBlocks::WATER());
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		self::assertSame([
			UpdateBlockPacket::DATA_LAYER_NORMAL => $translator->internalIdToNetworkId(VanillaBlocks::WATER()->getStateId()),
			UpdateBlockPacket::DATA_LAYER_LIQUID => $translator->internalIdToNetworkId(VanillaBlocks::AIR()->getStateId()),
		], $this->getUpdatedBlockIds($pos));
	}

	public function testUpdatePacketsSendWaterAndClearItsLayer() : void{
		$position = new Vector3(self::X, self::Y, self::Z);
		$slab = VanillaBlocks::OAK_SLAB();
		$water = VanillaBlocks::WATER()->setStill();
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		$this->world->setBlock($position, $slab);
		self::assertTrue($this->world->setWaterloggingAt(self::X, self::Y, self::Z, $water));

		$expectedMainId = $translator->internalIdToNetworkId($slab->getStateId());
		$expectedWaterId = $translator->internalIdToNetworkId($water->getStateId());
		self::assertSame([
			UpdateBlockPacket::DATA_LAYER_NORMAL => $expectedMainId,
			UpdateBlockPacket::DATA_LAYER_LIQUID => $expectedWaterId,
		], $this->getUpdatedBlockIds($position));

		self::assertTrue($this->world->setWaterloggingAt(self::X, self::Y, self::Z, null));
		self::assertSame([
			UpdateBlockPacket::DATA_LAYER_NORMAL => $expectedMainId,
			UpdateBlockPacket::DATA_LAYER_LIQUID => $translator->internalIdToNetworkId(VanillaBlocks::AIR()->getStateId()),
		], $this->getUpdatedBlockIds($position));
	}

	/** @return array<int, int> */
	private function getUpdatedBlockIds(Vector3 $position) : array{
		$result = [];
		foreach($this->world->createBlockUpdatePackets([$position]) as $packet){
			self::assertInstanceOf(UpdateBlockPacket::class, $packet);
			self::assertArrayNotHasKey($packet->dataLayerId, $result);
			$result[$packet->dataLayerId] = $packet->blockRuntimeId;
		}
		ksort($result);
		return $result;
	}

	/** @return iterable<string, array{bool}> */
	public static function bucketCancellation() : iterable{
		yield "allowed" => [false];
		yield "cancelled" => [true];
	}

	#[DataProvider("bucketCancellation")]
	public function testBucketFillsFromWaterloggedSlab(bool $cancelled) : void{
		$slab = VanillaBlocks::OAK_SLAB();
		$this->world->setBlockAt(self::X, self::Y, self::Z, $slab);
		$water = VanillaBlocks::WATER();
		self::assertTrue($this->world->setWaterloggingAt(self::X, self::Y, self::Z, $water));

		$this->interactWithBucket(fill: true, cancelled: $cancelled);

		self::assertSame($slab->getStateId(), $this->world->getBlockAt(self::X, self::Y, self::Z)->getStateId());
		self::assertSame($cancelled ? $water->getStateId() : null, $this->world->getWaterloggingAt(self::X, self::Y, self::Z)?->getStateId());
	}

	#[DataProvider("bucketCancellation")]
	public function testWaterBucketEmptiesIntoSlab(bool $cancelled) : void{
		$slab = VanillaBlocks::OAK_SLAB();
		$this->world->setBlockAt(self::X, self::Y, self::Z, $slab);

		$this->interactWithBucket(fill: false, cancelled: $cancelled);

		self::assertSame($slab->getStateId(), $this->world->getBlockAt(self::X, self::Y, self::Z)->getStateId());
		$water = $this->world->getWaterloggingAt(self::X, self::Y, self::Z);
		if($cancelled){
			self::assertNull($water);
		}else{
			self::assertNotNull($water);
			self::assertTrue($water->isSource());
		}
		self::assertSame(VanillaBlocks::AIR()->getStateId(), $this->world->getBlockAt(self::X, self::Y + 1, self::Z)->getStateId());
	}

	private function interactWithBucket(bool $fill, bool $cancelled) : void{
		$player = self::createPlayerStub();
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getInteractionHand")->willReturn(Hand::MAINHAND);
		$slab = $this->world->getBlockAt(self::X, self::Y, self::Z);
		$bucket = $fill ? VanillaItems::BUCKET() : VanillaItems::WATER_BUCKET();

		$events = HandlerListManager::global()->getListFor(PlayerBucketEvent::class);
		$calls = 0;
		$listener = new RegisteredListener(static function(PlayerBucketEvent $event) use (&$calls, $cancelled) : void{
			++$calls;
			if($cancelled){
				$event->cancel();
			}
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("waterlogging-test"));
		$events->register($listener);
		try{
			$returnedItems = [];
			$result = $bucket->onInteractBlock($player, $slab->getSide(Facing::UP), $slab, Facing::UP, Vector3::zero(), $returnedItems);
			self::assertSame($cancelled ? ItemUseResult::FAIL : ItemUseResult::SUCCESS, $result);
			self::assertSame(1, $calls);
			self::assertSame($cancelled ? 1 : 0, $bucket->getCount());
			self::assertCount($cancelled ? 0 : 1, $returnedItems);
			if(!$cancelled){
				$expected = $fill ? VanillaItems::WATER_BUCKET() : VanillaItems::BUCKET();
				self::assertSame($expected->getTypeId(), $returnedItems[0]->getTypeId());
			}
		}finally{
			$events->unregister($listener);
		}
	}
}
