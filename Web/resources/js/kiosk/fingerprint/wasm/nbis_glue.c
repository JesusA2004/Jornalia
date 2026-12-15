/*
 * Adaptador WebAssembly para NIST NBIS (mindtct + bozorth3, dominio público).
 * Mr. Clock, 2026. ESTADO: no compilado en desarrollo (ver build-nbis.sh).
 *
 *   int nbis_extract(const unsigned char *img, int w, int h, int ppi, int *out, int max)
 *     Extrae minucias con get_minutiae() de mindtct. Escribe por minucia 4 enteros
 *     (x, y, theta en grados ANSI/NIST, calidad 0–100). Devuelve el número de minucias
 *     o un valor negativo si falla.
 *
 *   int nbis_match(const int *probe, int np, const int *gallery, int ng)
 *     Puntaje de bozorth3 entre dos listas (x, y, theta) — mismo formato que .xyt.
 */
#include <stdlib.h>
#include <string.h>
#include <lfs.h>
#include <bozorth.h>

int nbis_extract(const unsigned char *img, int w, int h, int ppi, int *out, int max)
{
    MINUTIAE *minutiae = NULL;
    int *direction_map, *low_contrast_map, *low_flow_map, *high_curve_map, *quality_map;
    int map_w, map_h, bw, bh, bd;
    unsigned char *bdata;
    double ppmm = ppi / 25.4;
    int i, n;

    unsigned char *copy = (unsigned char *)malloc((size_t)w * h);
    if (!copy) {
        return -1;
    }
    memcpy(copy, img, (size_t)w * h);

    if (get_minutiae(&minutiae, &quality_map, &direction_map, &low_contrast_map,
                     &low_flow_map, &high_curve_map, &map_w, &map_h, &bdata, &bw, &bh, &bd,
                     copy, w, h, 8, ppmm, &lfsparms_V2)) {
        free(copy);
        return -2;
    }

    n = minutiae->num < max ? minutiae->num : max;
    for (i = 0; i < n; i++) {
        int x, y, t;
        lfs2nist_minutia_XYT(&x, &y, &t, minutiae->list[i], w, h);
        out[i * 4] = x;
        out[i * 4 + 1] = y;
        out[i * 4 + 2] = t;
        out[i * 4 + 3] = sround(minutiae->list[i]->reliability * 100.0);
    }

    free_minutiae(minutiae);
    free(quality_map);
    free(direction_map);
    free(low_contrast_map);
    free(low_flow_map);
    free(high_curve_map);
    free(bdata);
    free(copy);

    return n;
}

static struct xyt_struct *to_xyt(const int *v, int n)
{
    struct xyt_struct *s = (struct xyt_struct *)malloc(sizeof(struct xyt_struct));
    int i;
    if (!s) {
        return NULL;
    }
    if (n > MAX_BOZORTH_MINUTIAE) {
        n = MAX_BOZORTH_MINUTIAE;
    }
    s->nrows = n;
    for (i = 0; i < n; i++) {
        s->xcol[i] = v[i * 3];
        s->ycol[i] = v[i * 3 + 1];
        s->thetacol[i] = v[i * 3 + 2];
    }
    return s;
}

int nbis_match(const int *probe, int np, const int *gallery, int ng)
{
    struct xyt_struct *p = to_xyt(probe, np);
    struct xyt_struct *g = to_xyt(gallery, ng);
    int score;
    if (!p || !g) {
        free(p);
        free(g);
        return -1;
    }
    score = bozorth_main(p, g);
    free(p);
    free(g);
    return score;
}
