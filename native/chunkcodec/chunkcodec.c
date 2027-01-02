// SPDX-License-Identifier: LGPL-3.0-or-later
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include "Zend/zend_smart_str.h"
#include <stdint.h>
#include <string.h>

/* FastChunkSerializer v1: Y=-4..19, byte lengths big-endian, IDs native-endian. */
static const uint16_t word_bytes[17] = {
	0, 512, 1024, 1640, 2048, 2732, 3280, 0, 4096, 0, 0, 0, 0, 0, 0, 0, 8192
};

static inline void write_signed(smart_str *out, uint32_t value){
	uint32_t n = (value << 1) ^ (0u - (value >> 31));
	while(n >= 128){
		smart_str_appendc(out, (char) ((n & 127) | 128));
		n >>= 7;
	}
	smart_str_appendc(out, (char) n);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_chunkcodec, 0, 5, IS_ARRAY, 1)
	ZEND_ARG_TYPE_INFO(0, terrain, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, minY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, maxY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, blocks, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, biomes, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(erodia_chunk_blobs_v1){
	zend_string *terrain;
	zend_long min_y, max_y;
	HashTable *blocks, *biomes;
	ZEND_PARSE_PARAMETERS_START(5, 5)
		Z_PARAM_STR(terrain)
		Z_PARAM_LONG(min_y)
		Z_PARAM_LONG(max_y)
		Z_PARAM_ARRAY_HT(blocks)
		Z_PARAM_ARRAY_HT(biomes)
	ZEND_PARSE_PARAMETERS_END();

	const unsigned char *p = (const unsigned char *) ZSTR_VAL(terrain);
	const unsigned char *end = p + ZSTR_LEN(terrain);
	if(min_y < -4 || max_y > 19 || min_y > max_y || end - p < 2 || p[1] != 24){
		RETURN_NULL();
	}
	p += 2;
	smart_str section = {0}, climate = {0};
	int pending = 0;
	array_init(return_value);
	for(int y = -4; y <= max_y; ++y){
		if(end - p < 6 || p[0] != (unsigned char) y){
			goto fallback;
		}
		unsigned layers = p[5];
		p += 6;
		if(y >= min_y){
			if(layers == 0){
				++pending;
			}else{
				while(pending > 0){
					add_next_index_stringl(return_value, "\x08\x00", 2);
					--pending;
				}
				smart_str_appendc(&section, 8);
				smart_str_appendc(&section, (char) layers);
			}
		}

		for(unsigned i = 0; i <= layers; ++i){
			if(p == end){
				goto fallback;
			}
			unsigned bits = *p++;
			if(bits > 16 || (bits != 0 && word_bytes[bits] == 0)){
				goto fallback;
			}
			unsigned words = word_bytes[bits];
			if((size_t) (end - p) < words + 4){
				goto fallback;
			}
			const unsigned char *data = p;
			p += words;
			uint32_t bytes = ((uint32_t) p[0] << 24) | ((uint32_t) p[1] << 16) |
				((uint32_t) p[2] << 8) | p[3];
			p += 4;
			if(bytes == 0 || bytes % 4 || bytes / 4 > (1u << bits) || (size_t) (end - p) < bytes){
				goto fallback;
			}
			if(y < min_y){
				p += bytes;
				continue;
			}

			smart_str *out = i == layers ? &climate : &section;
			smart_str_appendc(out, (char) ((bits << 1) | 1));
			if(bits != 0){
				smart_str_appendl(out, (const char *) data, words);
				write_signed(out, bytes / 4);
			}
			for(uint32_t j = 0; j < bytes; j += 4){
				uint32_t id;
				memcpy(&id, p, sizeof(id));
				p += 4;
				if(i == layers){
					write_signed(out, zend_hash_index_exists(biomes, id) ? id : 0); /* ocean */
				}else{
					zval *mapped = zend_hash_index_find(blocks, id);
					if(mapped == NULL || Z_TYPE_P(mapped) != IS_LONG){
						goto fallback;
					}
					write_signed(out, (uint32_t) Z_LVAL_P(mapped));
				}
			}
		}
		if(y >= min_y && layers > 0){
			add_next_index_str(return_value, smart_str_extract(&section));
		}
	}
	add_next_index_str(return_value, smart_str_extract(&climate));
	return;

fallback:
	/* A cold translator, sparse layout or unsupported input goes through PocketMine. */
	smart_str_free(&section);
	smart_str_free(&climate);
	zval_ptr_dtor(return_value);
	RETURN_NULL();
}

static const zend_function_entry chunkcodec_functions[] = {
	PHP_FE(erodia_chunk_blobs_v1, arginfo_chunkcodec)
	PHP_FE_END
};

zend_module_entry chunkcodec_module_entry = {
	STANDARD_MODULE_HEADER,
	"chunkcodec", chunkcodec_functions,
	NULL, NULL, NULL, NULL, NULL,
	"0.1.0", STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_CHUNKCODEC
ZEND_GET_MODULE(chunkcodec)
#endif
