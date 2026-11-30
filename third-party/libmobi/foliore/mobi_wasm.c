/* SPDX-License-Identifier: LGPL-3.0-or-later */
/*
 * The app's mobi_conversion.c for the browser: the same libmobi calls, limits
 * and file names, but the book comes from memory and each extracted file is
 * handed to the page instead of written to a folder.
 */
#include <mobi.h>
#include <stdio.h>
#include <stdlib.h>

enum { CONVERSION_OK, CONVERSION_INVALID, CONVERSION_DRM, CONVERSION_UNSUPPORTED, CONVERSION_TOO_LARGE, CONVERSION_IO };

#define INPUT_LIMIT (256UL * 1024 * 1024)
#define TEXT_LIMIT (32UL * 1024 * 1024)
#define ENTRY_LIMIT (32UL * 1024 * 1024)
#define OUTPUT_LIMIT (512UL * 1024 * 1024)
#define ENTRY_COUNT_LIMIT 9998

__attribute__((import_module("foliore"), import_name("part")))
extern int foliore_part(const char *name, size_t name_length, const unsigned char *data, size_t size);

typedef struct { size_t bytes; size_t entries; int has_opf; } Budget;

static int write_parts(const MOBIPart *part, const char *prefix, Budget *budget) {
    for (; part; part = part->next) {
        if (!part->size) continue;
        if (!part->data || part->size > ENTRY_LIMIT || part->size > OUTPUT_LIMIT - budget->bytes ||
            ++budget->entries > ENTRY_COUNT_LIMIT) return CONVERSION_TOO_LARGE;
        budget->bytes += part->size;
        const MOBIFileMeta meta = mobi_get_filemeta_by_type(part->type);
        char name[64];
        int length;
        if (part->type == T_OPF) {
            if (budget->has_opf) return CONVERSION_INVALID;
            budget->has_opf = 1;
            length = snprintf(name, sizeof(name), "content.opf");
        } else {
            length = snprintf(name, sizeof(name), "%s%05zu.%s", prefix, part->uid, meta.extension);
        }
        if (length < 0 || (size_t) length >= sizeof(name)) return CONVERSION_IO;
        if (foliore_part(name, (size_t) length, part->data, part->size) != 0) return CONVERSION_IO;
    }
    return CONVERSION_OK;
}

__attribute__((export_name("foliore_alloc")))
void *foliore_alloc(size_t size) {
    return malloc(size);
}

__attribute__((export_name("foliore_free")))
void foliore_free(void *pointer) {
    free(pointer);
}

/* Reads the book at source (allocated with foliore_alloc) and reports each file through foliore_part. */
__attribute__((export_name("foliore_extract")))
int foliore_extract(unsigned char *source, size_t size) {
    if (!source || size == 0) return CONVERSION_INVALID;
    if (size > INPUT_LIMIT) return CONVERSION_TOO_LARGE;
    FILE *input = fmemopen(source, size, "rb");
    if (!input) return CONVERSION_IO;
    MOBIData *mobi = mobi_init();
    if (!mobi) { fclose(input); return CONVERSION_IO; }
    int result = CONVERSION_INVALID;
    MOBIRawml *rawml = NULL;
    const MOBI_RET loaded = mobi_load_file(mobi, input);
    fclose(input);
    if (loaded != MOBI_SUCCESS) goto cleanup;
    if (mobi_is_encrypted(mobi)) { result = CONVERSION_DRM; goto cleanup; }
    if (mobi_is_replica(mobi)) { result = CONVERSION_UNSUPPORTED; goto cleanup; }
    if (mobi_get_text_maxsize(mobi) > TEXT_LIMIT) { result = CONVERSION_TOO_LARGE; goto cleanup; }
    rawml = mobi_init_rawml(mobi);
    if (!rawml || mobi_parse_rawml(rawml, mobi) != MOBI_SUCCESS || !rawml->markup) goto cleanup;
    Budget budget = {0};
    result = write_parts(rawml->markup, "part", &budget);
    if (result != CONVERSION_OK) goto cleanup;
    /* The first flow is the unsplit raw document, already represented by markup. */
    result = write_parts(rawml->flow ? rawml->flow->next : NULL, "flow", &budget);
    if (result != CONVERSION_OK) goto cleanup;
    result = write_parts(rawml->resources, "resource", &budget);
    if (result == CONVERSION_OK && !budget.has_opf) result = CONVERSION_INVALID;
cleanup:
    if (rawml) mobi_free_rawml(rawml);
    mobi_free(mobi);
    return result;
}
