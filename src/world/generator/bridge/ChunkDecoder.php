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

namespace pocketmine\world\generator\bridge;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\LE;
use pocketmine\block\Block;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\convert\BlockStateDictionaryEntry;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function in_array;

/** @internal */
final class ChunkDecoder{
	/** @var array<int, BlockStateDictionaryEntry>|null */
	private static ?array $entriesByHash = null;
	/** @var array<int, int> Bedrock network hash => PocketMine state ID */
	private static array $stateIds = [];
	private static int $revision = -1;

	/** @return array<int, BlockStateDictionaryEntry> */
	private static function indexStates() : array{
		$index = [];
		foreach(BlockStateDictionary::getCanonicalEntries() as $entry){
			$id = $entry->getNetworkIdHash();
			if(isset($index[$id])){
				throw new GenerationException("Duplicate Bedrock block hash $id");
			}
			$index[$id] = $entry;
		}
		return $index;
	}

	private static function resolve(int $hash) : int{
		self::$entriesByHash ??= self::indexStates();
		$entry = self::$entriesByHash[$hash] ?? throw new GenerationException("Unknown Bedrock block hash $hash, check the generator version");
		$state = $entry->generateStateData();
		$deserializer = GlobalBlockStateHandlers::getDeserializer();
		try{
			return $deserializer->deserialize($state);
		}catch(BlockStateDeserializeException){
			// Match the LevelDB provider for vanilla blocks not implemented by PocketMine.
			return $deserializer->deserialize(GlobalBlockStateHandlers::getUnknownBlockStateData());
		}
	}

	private static function readPalette(ByteBufferReader $in, bool $blocks) : PalettedBlockArray{
		$bits = Byte::readUnsigned($in);
		$count = LE::readUnsignedShort($in);
		if(!in_array($bits, [0, 1, 2, 3, 4, 5, 6, 8, 16], true) || $count === 0 || $count > 4096 || $count > (1 << $bits)){
			throw new GenerationException("Invalid worldgen palette ($bits bits, $count entries)");
		}
		$palette = [];
		for($i = 0; $i < $count; ++$i){
			$id = LE::readSignedInt($in);
			if(!$blocks && ($id < 0 || $id > 65535)){
				throw new GenerationException("Invalid biome ID $id");
			}
			$palette[] = $blocks ? (self::$stateIds[$id] ??= self::resolve($id)) : $id;
		}
		$words = $in->readByteArray(PalettedBlockArray::getExpectedWordArraySize($bits));
		try{
			return PalettedBlockArray::fromData($bits, $words, $palette);
		}catch(\RuntimeException $e){
			// chunkutils validates the packed indices against the palette size.
			throw new GenerationException("Invalid worldgen palette: " . $e->getMessage(), 0, $e);
		}
	}

	public static function decode(string $data) : Chunk{
		$in = new ByteBufferReader($data);
		$revision = GlobalBlockStateHandlers::getDeserializer()->getRevision();
		if(self::$revision !== $revision){
			self::$stateIds = [];
			self::$revision = $revision;
		}
		try{
			if($in->readByteArray(4) !== "EWG1"){
				throw new GenerationException("Invalid worldgen protocol header");
			}
			$sections = [];
			for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
				$count = Byte::readUnsigned($in);
				if($count !== 1 && $count !== 2){
					throw new GenerationException("Invalid layer count $count");
				}
				$layers = [self::readPalette($in, true)];
				if($count === 2){
					$layers[] = self::readPalette($in, true);
				}elseif($layers[0]->getBitsPerBlock() === 0 && $layers[0]->getPalette()[0] === Block::EMPTY_STATE_ID){
					$layers = [];
				}
				$sections[$y] = new SubChunk(Block::EMPTY_STATE_ID, $layers, self::readPalette($in, false));
			}
			if($in->getUnreadLength() !== 0){
				throw new GenerationException("Unexpected data following worldgen chunk");
			}
			return new Chunk($sections, true);
		}catch(DataDecodeException|\ValueError|\InvalidArgumentException $e){
			throw new GenerationException("Invalid worldgen chunk: " . $e->getMessage(), 0, $e);
		}
	}
}
