/* Native ray casting for pocketmine\world\Explosion. Explosion.php holds the reference implementation: keep both in step. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include "php.h"
#include "ext/standard/info.h"
#if PHP_VERSION_ID >= 80200
#include "ext/random/php_random.h"
#else
#include "ext/standard/php_mt_rand.h"
#endif
#include "zend_exceptions.h"
#include <math.h>
#include <stdint.h>
#include <string.h>

#define PHP_BLAST_VERSION "1.0.0"
#define RAYS 16
#define RAY_COUNT (RAYS * RAYS * RAYS - (RAYS - 2) * (RAYS - 2) * (RAYS - 2))
#define STEP 0.3
#define MAX_RADIUS 512.0
/* Costs are never negative: these two mark states which neither slow a ray nor break. */
#define COST_AIR -1.0
#define COST_IGNORED -2.0
#define COLLISION_CUBE 1
#define COLLISION_NONE 2

static double rays[RAY_COUNT][3];

typedef struct {
	int bits; /* -1: no layer */
	uint32_t per_word;
	uint32_t palette_size;
	const char *words;
	void *values; /* one double or one int per palette entry */
} layer;

typedef struct {
	zval source;
	bool missing;
	layer layers[2];
	uint64_t seen[64];
} section;

typedef struct {
	int min[3], size[3];
	section **table;
	zend_fcall_info *fci;
	zend_fcall_info_cache *fcc;
	HashTable *map;
	zend_long air;
	bool collision;
} terrain;

static zend_always_inline int block_index(int x, int y, int z)
{
	return ((x & 15) << 8) | ((z & 15) << 4) | (y & 15);
}

static zend_always_inline uint32_t palette_offset(const layer *l, int index)
{
	uint32_t word;
	if (l->bits <= 0) {
		return 0;
	}
	memcpy(&word, l->words + (index / l->per_word) * 4, 4);
	word = (word >> ((index % l->per_word) * l->bits)) & ((1u << l->bits) - 1);
	return word < l->palette_size ? word : 0;
}

static double state_cost(const terrain *t, zend_long state)
{
	zval *entry;
	double resistance;
	if (state == t->air) {
		return COST_AIR;
	}
	entry = zend_hash_index_find_deref(t->map, state);
	resistance = entry == NULL ? 0.0 : zval_get_double(entry);
	return resistance >= 0 ? resistance : COST_IGNORED;
}

/* Reads [bits, words, palette] at the given offset of the loader's list. */
static bool read_layer(const terrain *t, HashTable *data, zend_ulong offset, layer *l)
{
	zval *bits = zend_hash_index_find_deref(data, offset);
	zval *words = zend_hash_index_find_deref(data, offset + 1);
	zval *palette = zend_hash_index_find_deref(data, offset + 2);
	zval *entry;
	uint32_t i = 0;

	l->bits = -1;
	if (bits == NULL) {
		return true;
	}
	if (Z_TYPE_P(bits) != IS_LONG || words == NULL || Z_TYPE_P(words) != IS_STRING || palette == NULL || Z_TYPE_P(palette) != IS_ARRAY) {
		return false;
	}
	l->palette_size = zend_hash_num_elements(Z_ARRVAL_P(palette));
	if (Z_LVAL_P(bits) < 0 || Z_LVAL_P(bits) > 16 || l->palette_size == 0) {
		return false;
	}
	l->per_word = Z_LVAL_P(bits) > 0 ? 32 / (uint32_t) Z_LVAL_P(bits) : 1;
	if (Z_LVAL_P(bits) > 0 && Z_STRLEN_P(words) < ((4096 + l->per_word - 1) / l->per_word) * 4) {
		return false;
	}
	l->bits = (int) Z_LVAL_P(bits);
	l->words = Z_STRVAL_P(words);
	l->values = safe_emalloc(l->palette_size, sizeof(double), 0);
	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(palette), entry) {
		const zend_long state = zval_get_long(entry);
		if (t->collision) {
			zval *info = zend_hash_index_find_deref(t->map, state);
			((int *) l->values)[i++] = info == NULL ? 0 : (int) zval_get_long(info);
		} else {
			((double *) l->values)[i++] = state_cost(t, state);
		}
	} ZEND_HASH_FOREACH_END();
	return true;
}

static section *load_section(terrain *t, int cx, int cy, int cz, section **slot)
{
	zval args[3];
	section *s = ecalloc(1, sizeof(section));
	*slot = s;
	ZVAL_UNDEF(&s->source);
	s->layers[0].bits = s->layers[1].bits = -1;
	ZVAL_LONG(&args[0], cx);
	ZVAL_LONG(&args[1], cy);
	ZVAL_LONG(&args[2], cz);
	t->fci->params = args;
	t->fci->param_count = 3;
	t->fci->retval = &s->source;
	if (zend_call_function(t->fci, t->fcc) != SUCCESS || EG(exception) != NULL) {
		return NULL;
	}
	if (Z_TYPE(s->source) != IS_ARRAY) {
		s->missing = true;
		return s;
	}
	if (!read_layer(t, Z_ARRVAL(s->source), 0, &s->layers[0]) || s->layers[0].bits < 0 ||
		(!t->collision && !read_layer(t, Z_ARRVAL(s->source), 3, &s->layers[1]))) {
		zend_value_error("Invalid section data");
		return NULL;
	}
	return s;
}

/* NULL means that an exception is pending. */
static zend_always_inline section *get_section(terrain *t, int x, int y, int z)
{
	const int cx = x >> 4, cy = y >> 4, cz = z >> 4;
	section **slot = &t->table[((cx - t->min[0]) * t->size[1] + cy - t->min[1]) * t->size[2] + cz - t->min[2]];
	return EXPECTED(*slot != NULL) ? *slot : load_section(t, cx, cy, cz, slot);
}

static void init_terrain(terrain *t, const int *min, const int *max)
{
	for (int i = 0; i < 3; ++i) {
		t->min[i] = min[i] >> 4;
		t->size[i] = (max[i] >> 4) - t->min[i] + 1;
	}
	t->table = ecalloc((size_t) t->size[0] * t->size[1] * t->size[2], sizeof(section *));
}

static void free_terrain(terrain *t)
{
	const size_t count = (size_t) t->size[0] * t->size[1] * t->size[2];
	for (size_t i = 0; i < count; ++i) {
		section *s = t->table[i];
		if (s != NULL) {
			for (int l = 0; l < 2; ++l) {
				if (s->layers[l].values != NULL) {
					efree(s->layers[l].values);
				}
			}
			zval_ptr_dtor(&s->source);
			efree(s);
		}
	}
	efree(t->table);
}

static bool valid_origin(double x, double y, double z)
{
	return zend_finite(x) && zend_finite(y) && zend_finite(z) && fabs(x) < 1e9 && fabs(y) < 1e9 && fabs(z) < 1e9;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_blast_rays, 0, 10, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, x, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, y, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, z, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, radius, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, minY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, maxY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, air, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, includeAir, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO(0, blastResistance, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, sectionLoader, IS_CALLABLE, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(blast_rays)
{
	double x, y, z, radius;
	zend_long min_y, max_y;
	bool include_air;
	zend_fcall_info fci;
	zend_fcall_info_cache fcc;
	terrain t = {0};
	int min[3], max[3];

	ZEND_PARSE_PARAMETERS_START(10, 10)
		Z_PARAM_DOUBLE(x)
		Z_PARAM_DOUBLE(y)
		Z_PARAM_DOUBLE(z)
		Z_PARAM_DOUBLE(radius)
		Z_PARAM_LONG(min_y)
		Z_PARAM_LONG(max_y)
		Z_PARAM_LONG(t.air)
		Z_PARAM_BOOL(include_air)
		Z_PARAM_ARRAY_HT(t.map)
		Z_PARAM_FUNC(fci, fcc)
	ZEND_PARSE_PARAMETERS_END();

	if (!valid_origin(x, y, z) || !(radius > 0 && radius <= MAX_RADIUS) || min_y < -32768 || max_y > 32768 || min_y >= max_y) {
		zend_value_error("Invalid explosion origin, radius or world height");
		RETURN_THROWS();
	}

	/* A ray in open air covers STEP blocks for each STEP * 0.75 of force. */
	const double reach = radius * 1.3 / 0.75 + 2;
	const double origin[3] = {x, y, z};
	for (int i = 0; i < 3; ++i) {
		min[i] = (int) floor(origin[i] - reach);
		max[i] = (int) floor(origin[i] + reach);
	}
	min[1] = (int) MAX(min[1], min_y);
	max[1] = (int) MIN(max[1], max_y - 1);
	array_init(return_value);
	if (min[1] > max[1]) {
		return;
	}
	t.fci = &fci;
	t.fcc = &fcc;
	init_terrain(&t, min, max);

	for (int ray = 0; ray < RAY_COUNT; ++ray) {
		double px = x, py = y, pz = z;
		double force = radius * ((double) php_mt_rand_range(700, 1300) / 1000);
		for (; force > 0; force -= STEP * 0.75) {
			const int bx = (int) floor(px), by = (int) floor(py), bz = (int) floor(pz);
			section *s;
			double cost;
			px += rays[ray][0];
			py += rays[ray][1];
			pz += rays[ray][2];
			if (by < min_y || by >= max_y) {
				continue;
			}
			s = get_section(&t, bx, by, bz);
			if (UNEXPECTED(s == NULL)) {
				goto done;
			}
			if (s->missing) {
				continue;
			}
			const int index = block_index(bx, by, bz);
			cost = ((double *) s->layers[0].values)[palette_offset(&s->layers[0], index)];
			if (cost == COST_IGNORED) {
				continue;
			}
			if (s->layers[1].bits >= 0) {
				cost = MAX(cost, ((double *) s->layers[1].values)[palette_offset(&s->layers[1], index)]);
			}
			if (cost >= 0) {
				force -= (cost / 5 + 0.3) * STEP;
			} else if (!include_air) {
				continue;
			}
			if (force > 0 && !(s->seen[index >> 6] & ((uint64_t) 1 << (index & 63)))) {
				s->seen[index >> 6] |= (uint64_t) 1 << (index & 63);
				add_next_index_long(return_value, bx);
				add_next_index_long(return_value, by);
				add_next_index_long(return_value, bz);
			}
		}
	}
done:
	free_terrain(&t);
	if (EG(exception) != NULL) {
		RETURN_THROWS();
	}
}

static double boundary_distance(double s, double ds)
{
	if (ds == 0) {
		return ZEND_INFINITY;
	}
	if (ds < 0) {
		s = -s;
		ds = -ds;
		if (floor(s) == s) {
			return 0;
		}
	}
	return (1 - (s - floor(s))) / ds;
}

/* Whether the segment crosses the surface of the box, like AxisAlignedBB::calculateIntercept(). */
static bool crosses_box(const double *a, const double *b, const double *box)
{
	for (int axis = 0; axis < 3; ++axis) {
		const double d = b[axis] - a[axis];
		const int u = (axis + 1) % 3, v = (axis + 2) % 3;
		if (d * d < 0.0000001) {
			continue;
		}
		for (int side = 0; side < 2; ++side) {
			const double f = (box[axis + side * 3] - a[axis]) / d;
			if (f < 0 || f > 1) {
				continue;
			}
			const double pu = a[u] + (b[u] - a[u]) * f, pv = a[v] + (b[v] - a[v]) * f;
			if (pu >= box[u] && pu <= box[u + 3] && pv >= box[v] && pv <= box[v + 3]) {
				return true;
			}
		}
	}
	return false;
}

/* Custom shapes come from PHP, once per block and call. -1 means that an exception is pending. */
static int crosses_shape(const double *a, const double *b, int x, int y, int z, HashTable *cache, zend_fcall_info *fci, zend_fcall_info_cache *fcc)
{
	const int key[3] = {x, y, z};
	zval *boxes = zend_hash_str_find(cache, (const char *) key, sizeof(key));
	zval *box;
	if (boxes == NULL) {
		zval result, args[3];
		ZVAL_UNDEF(&result);
		ZVAL_LONG(&args[0], x);
		ZVAL_LONG(&args[1], y);
		ZVAL_LONG(&args[2], z);
		fci->params = args;
		fci->param_count = 3;
		fci->retval = &result;
		if (zend_call_function(fci, fcc) != SUCCESS || EG(exception) != NULL || Z_TYPE(result) != IS_ARRAY) {
			zval_ptr_dtor(&result);
			if (EG(exception) == NULL) {
				zend_type_error("The shape loader must return an array");
			}
			return -1;
		}
		boxes = zend_hash_str_update(cache, (const char *) key, sizeof(key), &result);
	}
	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(boxes), box) {
		double bounds[6];
		int i = 0;
		zval *value;
		ZVAL_DEREF(box);
		if (Z_TYPE_P(box) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(box)) != 6) {
			zend_value_error("A box must have six bounds");
			return -1;
		}
		ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(box), value) {
			bounds[i++] = zval_get_double(value);
		} ZEND_HASH_FOREACH_END();
		if (crosses_box(a, b, bounds)) {
			return 1;
		}
	} ZEND_HASH_FOREACH_END();
	return 0;
}

/* Same walk as VoxelRayTrace::betweenPoints(). 1 if blocked, 0 if clear, -1 if an exception is pending. */
static int is_blocked(terrain *t, const double *a, const double *b, zend_long min_y, zend_long max_y, HashTable *cache, zend_fcall_info *fci, zend_fcall_info_cache *fcc)
{
	int pos[3], step[3];
	double max[3], delta[3];
	const double dx = b[0] - a[0], dy = b[1] - a[1], dz = b[2] - a[2];
	const double squared = dx * dx + dy * dy + dz * dz;
	const double length = sqrt(squared);
	const double d[3] = {dx, dy, dz};
	if (!(squared > 0)) {
		return 0;
	}
	for (int i = 0; i < 3; ++i) {
		const double direction = d[i] / length;
		pos[i] = (int) floor(a[i]);
		step[i] = (direction > 0) - (direction < 0);
		max[i] = boundary_distance(a[i], direction);
		delta[i] = direction == 0 ? 0 : step[i] / direction;
	}
	for (;;) {
		if (pos[1] >= min_y && pos[1] < max_y) {
			section *s = get_section(t, pos[0], pos[1], pos[2]);
			if (UNEXPECTED(s == NULL)) {
				return -1;
			}
			if (!s->missing) {
				const int info = ((int *) s->layers[0].values)[palette_offset(&s->layers[0], block_index(pos[0], pos[1], pos[2]))];
				if (info == COLLISION_CUBE) {
					return 1;
				}
				if (info != COLLISION_NONE) {
					const int hit = crosses_shape(a, b, pos[0], pos[1], pos[2], cache, fci, fcc);
					if (hit != 0) {
						return hit;
					}
				}
			}
		}
		const int axis = max[0] < max[1] && max[0] < max[2] ? 0 : (max[1] < max[2] ? 1 : 2);
		if (max[axis] > length) {
			return 0;
		}
		pos[axis] += step[axis];
		max[axis] += delta[axis];
	}
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_blast_exposure, 0, 9, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, x, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, y, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, z, IS_DOUBLE, 0)
	ZEND_ARG_TYPE_INFO(0, minY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, maxY, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, boxes, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, collisionInfo, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, sectionLoader, IS_CALLABLE, 0)
	ZEND_ARG_TYPE_INFO(0, shapeLoader, IS_CALLABLE, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(blast_exposure)
{
	double origin[3];
	zend_long min_y, max_y;
	HashTable *boxes, cache;
	zend_fcall_info fci, shape_fci;
	zend_fcall_info_cache fcc, shape_fcc;
	terrain t = {0};
	int min[3], max[3];
	zval *value;
	uint32_t count, n = 0;
	double *bounds;

	ZEND_PARSE_PARAMETERS_START(9, 9)
		Z_PARAM_DOUBLE(origin[0])
		Z_PARAM_DOUBLE(origin[1])
		Z_PARAM_DOUBLE(origin[2])
		Z_PARAM_LONG(min_y)
		Z_PARAM_LONG(max_y)
		Z_PARAM_ARRAY_HT(boxes)
		Z_PARAM_ARRAY_HT(t.map)
		Z_PARAM_FUNC(fci, fcc)
		Z_PARAM_FUNC(shape_fci, shape_fcc)
	ZEND_PARSE_PARAMETERS_END();

	count = zend_hash_num_elements(boxes);
	if (!valid_origin(origin[0], origin[1], origin[2]) || count % 6 != 0 || min_y < -32768 || max_y > 32768 || min_y >= max_y) {
		zend_value_error("Invalid explosion origin, boxes or world height");
		RETURN_THROWS();
	}
	array_init_size(return_value, count / 6);
	if (count == 0) {
		return;
	}
	bounds = safe_emalloc(count, sizeof(double), 0);
	for (int i = 0; i < 3; ++i) {
		min[i] = max[i] = (int) floor(origin[i]);
	}
	ZEND_HASH_FOREACH_VAL(boxes, value) {
		const int axis = n % 3;
		const double bound = zval_get_double(value);
		/* Sample points can sit up to half a block outside the box. */
		if (!zend_finite(bound) || fabs(bound - origin[axis]) > 4 * MAX_RADIUS) {
			efree(bounds);
			zend_value_error("A box is too far from the explosion");
			RETURN_THROWS();
		}
		bounds[n++] = bound;
		min[axis] = MIN(min[axis], (int) floor(bound) - 2);
		max[axis] = MAX(max[axis], (int) floor(bound) + 2);
	} ZEND_HASH_FOREACH_END();
	min[1] = (int) MAX(min[1], min_y);
	max[1] = (int) MIN(max[1], max_y - 1);
	if (min[1] > max[1]) {
		min[1] = max[1] = (int) min_y;
	}
	t.fci = &fci;
	t.fcc = &fcc;
	t.collision = true;
	init_terrain(&t, min, max);
	zend_hash_init(&cache, 8, NULL, ZVAL_PTR_DTOR, 0);

	for (uint32_t i = 0; i < count; i += 6) {
		const double *box = bounds + i;
		double diff[3], point[3];
		zend_long hits = 0, checks = 0;
		for (int axis = 0; axis < 3; ++axis) {
			diff[axis] = (box[axis + 3] - box[axis]) * 2 + 1;
			if (!(diff[axis] >= 1)) {
				zend_value_error("A box has negative dimensions");
				goto done;
			}
		}
		const double offset_x = (1.0 - (floor(diff[0]) / diff[0])) / 2.0;
		const double offset_z = (1.0 - (floor(diff[2]) / diff[2])) / 2.0;
		for (double x = 0.0; x <= 1.0; x += 1.0 / diff[0]) {
			point[0] = box[0] + x * (box[3] - box[0]) + offset_x;
			for (double y = 0.0; y <= 1.0; y += 1.0 / diff[1]) {
				point[1] = box[1] + y * (box[4] - box[1]);
				for (double z = 0.0; z <= 1.0; z += 1.0 / diff[2]) {
					point[2] = box[2] + z * (box[5] - box[2]) + offset_z;
					const int blocked = is_blocked(&t, origin, point, min_y, max_y, &cache, &shape_fci, &shape_fcc);
					if (UNEXPECTED(blocked < 0)) {
						goto done;
					}
					hits += !blocked;
					++checks;
				}
			}
		}
		add_next_index_double(return_value, (double) hits / (double) checks);
	}
done:
	zend_hash_destroy(&cache);
	free_terrain(&t);
	efree(bounds);
	if (EG(exception) != NULL) {
		RETURN_THROWS();
	}
}

PHP_MINIT_FUNCTION(blast)
{
	int n = 0;
	const int last = RAYS - 1;
	for (int i = 0; i < RAYS; ++i) {
		for (int j = 0; j < RAYS; ++j) {
			for (int k = 0; k < RAYS; ++k) {
				if (i == 0 || i == last || j == 0 || j == last || k == 0 || k == last) {
					const double x = (double) i / last * 2 - 1, y = (double) j / last * 2 - 1, z = (double) k / last * 2 - 1;
					const double length = sqrt(x * x + y * y + z * z);
					rays[n][0] = x / length * STEP;
					rays[n][1] = y / length * STEP;
					rays[n++][2] = z / length * STEP;
				}
			}
		}
	}
	return SUCCESS;
}

PHP_MINFO_FUNCTION(blast)
{
	php_info_print_table_start();
	php_info_print_table_row(2, "blast support", "enabled");
	php_info_print_table_row(2, "Version", PHP_BLAST_VERSION);
	php_info_print_table_end();
}

static const zend_function_entry blast_functions[] = {
	PHP_FE(blast_rays, arginfo_blast_rays)
	PHP_FE(blast_exposure, arginfo_blast_exposure)
	PHP_FE_END
};

zend_module_entry blast_module_entry = {
	STANDARD_MODULE_HEADER, "blast", blast_functions, PHP_MINIT(blast), NULL, NULL, NULL, PHP_MINFO(blast), PHP_BLAST_VERSION, STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_BLAST
ZEND_GET_MODULE(blast)
#endif
