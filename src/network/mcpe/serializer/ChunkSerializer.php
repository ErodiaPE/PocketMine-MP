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

namespace pocketmine\network\mcpe\serializer;

use pmmp\encoding\BE;
use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\block\tile\Spawnable;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\nbt\TreeRoot;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function count;
use function function_exists;
use function nbt_write;
use function str_repeat;
use function unpack;
use const NBT_FORMAT_NETWORK;

final class ChunkSerializer{
	private function __construct(){
		//NOOP
	}

	/**
	 * Returns the min/max subchunk index expected in the protocol.
	 * This has no relation to the world height supported by PM.
	 *
	 * @phpstan-param DimensionIds::* $dimensionId
	 * @return int[]
	 * @phpstan-return array{int, int}
	 */
	public static function getDimensionChunkBounds(int $dimensionId) : array{
		return match($dimensionId){
			DimensionIds::OVERWORLD => [-4, 19],
			DimensionIds::NETHER => [0, 7],
			DimensionIds::THE_END => [0, 15],
			default => throw new \InvalidArgumentException("Unknown dimension ID $dimensionId"),
		};
	}

	/**
	 * Returns the number of subchunks that will be sent from the given chunk.
	 * Chunks are sent in a stack, so every chunk below the top non-empty one must be sent.
	 *
	 * @phpstan-param DimensionIds::* $dimensionId
	 */
	public static function getSubChunkCount(Chunk $chunk, int $dimensionId) : int{
		//if the protocol world bounds ever exceed the PM supported bounds again in the future, we might need to
		//polyfill some stuff here
		[$minSubChunkIndex, $maxSubChunkIndex] = self::getDimensionChunkBounds($dimensionId);
		for($y = $maxSubChunkIndex, $count = $maxSubChunkIndex - $minSubChunkIndex + 1; $y >= $minSubChunkIndex; --$y, --$count){
			if($chunk->getSubChunk($y)->isEmptyFast()){
				continue;
			}
			return $count;
		}

		return 0;
	}

	/**
	 * @phpstan-param DimensionIds::* $dimensionId
	 */
	public static function serializeFullChunk(Chunk $chunk, int $dimensionId, BlockTranslator $blockTranslator, ?string $tiles = null) : string{
		$stream = new ByteBufferWriter();

		$subChunkCount = self::getSubChunkCount($chunk, $dimensionId);
		$writtenCount = 0;

		[$minSubChunkIndex, $maxSubChunkIndex] = self::getDimensionChunkBounds($dimensionId);
		for($y = $minSubChunkIndex; $writtenCount < $subChunkCount; ++$y, ++$writtenCount){
			self::serializeSubChunk($chunk->getSubChunk($y), $blockTranslator, $stream, false);
		}

		$biomeIdMap = LegacyBiomeIdToStringIdMap::getInstance();
		//all biomes must always be written :(
		for($y = $minSubChunkIndex; $y <= $maxSubChunkIndex; ++$y){
			self::serializeBiomePalette($chunk->getSubChunk($y)->getBiomeArray(), $biomeIdMap, $stream);
		}

		Byte::writeUnsigned($stream, 0); //border block array count
		//Border block entry format: 1 byte (4 bits X, 4 bits Z). These are however useless since they crash the regular client.

		if($tiles !== null){
			$stream->writeByteArray($tiles);
		}else{
			$stream->writeByteArray(self::serializeTiles($chunk));
		}
		return $stream->getData();
	}

	/**
	 * @internal Encodes a snapshot produced by FastChunkSerializer::serializeTerrain().
	 *
	 * @phpstan-param DimensionIds::* $dimensionId
	 * @return array{int, string} subchunk count and full chunk payload
	 */
	public static function serializeFullChunkFromTerrain(string $terrain, int $dimensionId, BlockTranslator $blockTranslator, string $tiles) : array{
		[$minSubChunkIndex, $maxSubChunkIndex] = self::getDimensionChunkBounds($dimensionId);
		$reader = new ByteBufferReader($terrain);
		Byte::readUnsigned($reader); //terrain flags
		$sectionCount = Byte::readUnsigned($reader);
		$blocks = new ByteBufferWriter();
		$biomes = new ByteBufferWriter();
		$biomeIdMap = LegacyBiomeIdToStringIdMap::getInstance();
		$subChunkCount = 0;
		$pendingEmpty = 0;

		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= $maxSubChunkIndex; ++$y){
			if($sectionCount !== Chunk::MAX_SUBCHUNKS || Byte::readSigned($reader) !== $y){
				// Chunk subclasses can return sparse or unordered sections. Restore their Y indexes and missing biomes.
				$chunk = FastChunkSerializer::deserializeTerrain($terrain);
				return [
					self::getSubChunkCount($chunk, $dimensionId),
					self::serializeFullChunk($chunk, $dimensionId, $blockTranslator, $tiles)
				];
			}
			BE::readUnsignedInt($reader); //empty block ID
			$layerCount = Byte::readUnsigned($reader);
			$inBounds = $y >= $minSubChunkIndex;
			if($inBounds){
				if($layerCount === 0){
					//Only write empty subchunks if a later subchunk has block layers.
					++$pendingEmpty;
				}else{
					if($pendingEmpty > 0){
						$blocks->writeByteArray(str_repeat("\x08\x00", $pendingEmpty));
						$pendingEmpty = 0;
					}
					$subChunkCount = $y - $minSubChunkIndex + 1;
					Byte::writeUnsigned($blocks, 8); //version
					Byte::writeUnsigned($blocks, $layerCount);
				}
			}

			//The biome palette follows the block layers even in empty subchunks.
			for($layer = 0; $layer <= $layerCount; ++$layer){
				$bits = Byte::readUnsigned($reader);
				$wordSize = PalettedBlockArray::getExpectedWordArraySize($bits);
				if(!$inBounds){
					$reader->setOffset($reader->getOffset() + $wordSize);
					$paletteSize = BE::readUnsignedInt($reader);
					$reader->setOffset($reader->getOffset() + $paletteSize);
					continue;
				}

				$isBiome = $layer === $layerCount;
				$stream = $isBiome ? $biomes : $blocks;
				Byte::writeUnsigned($stream, ($bits << 1) | 1);
				if($bits !== 0){
					$stream->writeByteArray($reader->readByteArray($wordSize));
				}
				$paletteSize = BE::readUnsignedInt($reader);
				if($bits !== 0){
					VarInt::writeSignedInt($stream, $paletteSize >> 2);
				}
				/** @var int[] $palette */
				$palette = unpack("L*", $reader->readByteArray($paletteSize));
				foreach($palette as $id){
					$networkId = $isBiome ?
						($biomeIdMap->legacyToString($id) !== null ? $id : BiomeIds::OCEAN) :
						$blockTranslator->internalIdToNetworkId($id);
					VarInt::writeSignedInt($stream, $networkId);
				}
			}
		}

		return [$subChunkCount, $blocks->getData() . $biomes->getData() . "\x00" . $tiles]; //zero border blocks
	}

	public static function serializeSubChunk(SubChunk $subChunk, BlockTranslator $blockTranslator, ByteBufferWriter $stream, bool $persistentBlockStates) : void{
		$layers = $subChunk->getBlockLayersReadOnly();
		Byte::writeUnsigned($stream, 8); //version

		Byte::writeUnsigned($stream, count($layers));

		$blockStateDictionary = $blockTranslator->getBlockStateDictionary();

		foreach($layers as $blocks){
			$bitsPerBlock = $blocks->getBitsPerBlock();
			$words = $blocks->getWordArray();
			Byte::writeUnsigned($stream, ($bitsPerBlock << 1) | ($persistentBlockStates ? 0 : 1));
			$stream->writeByteArray($words);
			$palette = $blocks->getPalette();

			if($bitsPerBlock !== 0){
				VarInt::writeSignedInt($stream, count($palette)); //yes, this is intentionally zigzag
			}
			if($persistentBlockStates){
				$useNativeNbt = function_exists('nbt_write');
				$nbtSerializer = $useNativeNbt ? null : new NetworkNbtSerializer();
				foreach($palette as $p){
					//TODO: introduce a binary cache for this
					$state = $blockStateDictionary->generateDataFromStateId($blockTranslator->internalIdToNetworkId($p));
					if($state === null){
						$state = $blockTranslator->getFallbackStateData();
					}

					$root = new TreeRoot($state->toNbt());
					$stream->writeByteArray($nbtSerializer !== null ? $nbtSerializer->write($root) : nbt_write($root, NBT_FORMAT_NETWORK));
				}
			}else{
				//we would use writeSignedIntArray() here, but the gains of writing in batch are negated by the cost of
				//allocating a temporary array for the mapped palette IDs, especially for small palettes
				foreach($palette as $p){
					VarInt::writeSignedInt($stream, $blockTranslator->internalIdToNetworkId($p));
				}
			}
		}
	}

	private static function serializeBiomePalette(PalettedBlockArray $biomePalette, LegacyBiomeIdToStringIdMap $biomeIdMap, ByteBufferWriter $stream) : void{
		$biomePaletteBitsPerBlock = $biomePalette->getBitsPerBlock();
		Byte::writeUnsigned($stream, ($biomePaletteBitsPerBlock << 1) | 1); //the last bit is non-persistence (like for blocks), though it has no effect on biomes since they always use integer IDs
		$stream->writeByteArray($biomePalette->getWordArray());

		$biomePaletteArray = $biomePalette->getPalette();
		if($biomePaletteBitsPerBlock !== 0){
			VarInt::writeSignedInt($stream, count($biomePaletteArray));
		}

		foreach($biomePaletteArray as $p){
			//we would use writeSignedIntArray() here, but the gains of writing in batch are negated by the cost of
			//allocating a temporary array for the mapped palette IDs, especially for small palettes
			VarInt::writeSignedInt($stream, $biomeIdMap->legacyToString($p) !== null ? $p : BiomeIds::OCEAN);
		}
	}

	public static function serializeTiles(Chunk $chunk) : string{
		$stream = new ByteBufferWriter();
		foreach($chunk->getTiles() as $tile){
			if($tile instanceof Spawnable){
				$stream->writeByteArray($tile->getSerializedSpawnCompound()->getEncodedNbt());
			}
		}

		return $stream->getData();
	}
}
