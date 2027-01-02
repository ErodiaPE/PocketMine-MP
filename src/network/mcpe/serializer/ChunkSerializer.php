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
use pmmp\encoding\LE;
use pmmp\encoding\VarInt;
use pocketmine\block\tile\Spawnable;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\nbt\TreeRoot;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\Dimension;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function count;
use function erodia_chunk_blobs_v1;
use function function_exists;
use function implode;
use function nbt_write;
use function pack;
use function strlen;
use function unpack;
use const NBT_FORMAT_NETWORK;

final class ChunkSerializer{
	private function __construct(){
		//NOOP
	}

	/**
	 * Returns the min/max subchunk index expected in the protocol.
	 * Providers may store more sections than are visible in this dimension.
	 *
	 * @phpstan-param DimensionIds::* $dimensionId
	 * @return int[]
	 * @phpstan-return array{int, int}
	 */
	public static function getDimensionChunkBounds(int $dimensionId) : array{
		$dimension = Dimension::tryFrom($dimensionId) ?? throw new \InvalidArgumentException("Unknown dimension ID $dimensionId");
		return [$dimension->getMinY() >> SubChunk::COORD_BIT_SIZE, ($dimension->getMaxY() - 1) >> SubChunk::COORD_BIT_SIZE];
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
		$blobs = self::serializeBlobsFromTerrain($terrain, $dimensionId, $blockTranslator);
		$count = count($blobs) - 1;
		$blobs[] = self::serializeUncachedData($tiles);
		return [$count, implode("", $blobs)];
	}

	/**
	 * @internal Returns the part of the chunk payload which is never stored in the client's cache.
	 */
	public static function serializeUncachedData(string $tiles) : string{
		return "\x00" . $tiles; //zero border blocks
	}

	/**
	 * @internal Same as {@link self::serializeFullChunkFromTerrain()}, but returns the pieces which can be cached by the
	 * client separately.
	 *
	 * @phpstan-param DimensionIds::* $dimensionId
	 * @return string[] one per subchunk, followed by the biomes
	 * @phpstan-return non-empty-list<string>
	 */
	public static function serializeBlobsFromTerrain(string $terrain, int $dimensionId, BlockTranslator $blockTranslator) : array{
		[$minSubChunkIndex, $maxSubChunkIndex] = self::getDimensionChunkBounds($dimensionId);
		//Tiny uniform snapshots were faster in PHP under sustained AsyncPool load.
		if(strlen($terrain) >= 768 && function_exists('erodia_chunk_blobs_v1')){
			$native = erodia_chunk_blobs_v1(
				$terrain, $minSubChunkIndex, $maxSubChunkIndex,
				$blockTranslator->getCachedNetworkIds(),
				LegacyBiomeIdToStringIdMap::getInstance()->getLegacyToStringMap()
			);
			if($native !== null){
				return $native;
			}
			//The PHP path populates a cold translator and handles nonstandard section layouts.
		}
		$reader = new ByteBufferReader($terrain);
		Byte::readUnsigned($reader); //terrain flags
		$sectionCount = Byte::readUnsigned($reader);
		$blobs = [];
		$blocks = new ByteBufferWriter();
		$biomes = new ByteBufferWriter();
		$biomeIdMap = LegacyBiomeIdToStringIdMap::getInstance();
		$pendingEmpty = 0;
		//FastChunkSerializer writes palette entries in native byte order.
		$littleEndian = pack("L", 1) === "\x01\x00\x00\x00";

		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= $maxSubChunkIndex; ++$y){
			if($sectionCount !== Chunk::MAX_SUBCHUNKS || Byte::readSigned($reader) !== $y){
				// Chunk subclasses can return sparse or unordered sections. Restore their Y indexes and missing biomes.
				$chunk = FastChunkSerializer::deserializeTerrain($terrain);
				return self::serializeBlobs($chunk, $dimensionId, $blockTranslator);
			}
			BE::readUnsignedInt($reader); //empty block ID
			$layerCount = Byte::readUnsigned($reader);
			$inBounds = $y >= $minSubChunkIndex;
			if($inBounds){
				if($layerCount === 0){
					//Only write empty subchunks if a later subchunk has block layers.
					++$pendingEmpty;
				}else{
					for(; $pendingEmpty > 0; --$pendingEmpty){
						$blobs[] = "\x08\x00";
					}
					$blocks->clear();
					Byte::writeUnsigned($blocks, 8); //version
					Byte::writeUnsigned($blocks, $layerCount);
				}
			}

			//The biome palette follows the block layers even in empty subchunks.
			for($layer = 0; $layer <= $layerCount; ++$layer){
				$bits = Byte::readUnsigned($reader);
				$wordSize = $bits === 0 ? 0 : PalettedBlockArray::getExpectedWordArraySize($bits);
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
				//Read small palettes directly. Bulk unpacking is cheaper for large palettes.
				if($littleEndian && $paletteSize <= 64 && ($paletteSize & 3) === 0){
					if($isBiome){
						for($i = 0; $i < $paletteSize; $i += 4){
							$id = LE::readUnsignedInt($reader);
							VarInt::writeSignedInt($stream, $biomeIdMap->legacyToString($id) !== null ? $id : BiomeIds::OCEAN);
						}
					}else{
						for($i = 0; $i < $paletteSize; $i += 4){
							VarInt::writeSignedInt($stream, $blockTranslator->internalIdToNetworkId(LE::readUnsignedInt($reader)));
						}
					}
					continue;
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
			if($inBounds && $layerCount > 0){
				$blobs[] = $blocks->getData();
			}
		}

		$blobs[] = $biomes->getData();
		return $blobs;
	}

	/**
	 * @phpstan-param DimensionIds::* $dimensionId
	 * @return string[]
	 * @phpstan-return non-empty-list<string>
	 */
	private static function serializeBlobs(Chunk $chunk, int $dimensionId, BlockTranslator $blockTranslator) : array{
		[$minSubChunkIndex, $maxSubChunkIndex] = self::getDimensionChunkBounds($dimensionId);
		$blobs = [];
		for($i = 0, $count = self::getSubChunkCount($chunk, $dimensionId); $i < $count; ++$i){
			$stream = new ByteBufferWriter();
			self::serializeSubChunk($chunk->getSubChunk($minSubChunkIndex + $i), $blockTranslator, $stream, false);
			$blobs[] = $stream->getData();
		}
		$stream = new ByteBufferWriter();
		$biomeIdMap = LegacyBiomeIdToStringIdMap::getInstance();
		for($y = $minSubChunkIndex; $y <= $maxSubChunkIndex; ++$y){
			self::serializeBiomePalette($chunk->getSubChunk($y)->getBiomeArray(), $biomeIdMap, $stream);
		}
		$blobs[] = $stream->getData();
		return $blobs;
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
		$tiles = $chunk->getTiles();
		if($tiles === []){
			return "";
		}
		$stream = new ByteBufferWriter();
		foreach($tiles as $tile){
			if($tile instanceof Spawnable){
				$stream->writeByteArray($tile->getSerializedSpawnCompound()->getEncodedNbt());
			}
		}

		return $stream->getData();
	}
}
