/* Mes vinyles — recadrage de la pochette à la prise de vue.
 *
 * Module autonome, sans dépendance : détection du quadrilatère, ajustement
 * manuel des quatre coins, correction de perspective et aperçu carré.
 * Tout est calculé localement ; l'image produite remplace la photo dans le
 * flux d'import existant. Aucun filtre de type « document numérisé ».
 */
(() => {
    'use strict';

    const DETECT_EDGE = 420;        // côté maximal de l'image analysée
    const OUTPUT_MIN = 400;         // côté minimal de l'image recadrée
    const OUTPUT_MAX = 1200;        // côté maximal (aligné sur cover_px)
    const PREVIEW_SIZE = 220;       // canvas d'aperçu (affiché à 56 px)
    const JPEG_QUALITY = 0.9;
    const TOUCH_RADIUS = 26;        // rayon de préhension d'un coin (px CSS)
    const LOUPE_SIZE = 108;         // côté de la loupe (px CSS)
    const LOUPE_ZOOM = 3;

    const TUNING = {
        detectEdge: DETECT_EDGE,
        thresholdFloor: 22,
        thresholdGain: 0.5,
        thresholdCap: 200,
        ridge: 1.5,
        minVotes: 40,
        peakMin: 10,
        peakWindow: 2,
        lineLimit: 18,
        dupAngle: 0.3,
        dupDist: 0.05,
        cornerMargin: 0.04,
        cornerLimit: 14,
        cornerSpread: 0.05,
        minAreaRatio: 0.07,
        minEdgeRatio: 0.12,
        minAngle: 45,
        maxAngle: 135,
        supportFactor: 0.4,
        supportMin: 0,
        uniformity: 0.2,
        areaPower: 1.0,
        weighted: false,
        weightScale: 0.02,
        sideRadius: 1,
    };
    let override = null;            // réglages de test

    let session = null;             // recadrage en cours
    let ui = null;                  // dialogue réutilisé, créé à la première ouverture
    let resolver = null;            // promesse en attente

    const clamp = (value, min, max) => (value < min ? min : value > max ? max : value);
    const dist = (a, b) => Math.hypot(b.x - a.x, b.y - a.y);

    // --- Géométrie -----------------------------------------------------------

    function polygonArea(points) {
        let area = 0;
        for (let i = 0; i < points.length; i++) {
            const a = points[i];
            const b = points[(i + 1) % points.length];
            area += a.x * b.y - b.x * a.y;
        }
        return Math.abs(area) / 2;
    }

    function cornerAngle(prev, point, next) {
        const ax = prev.x - point.x;
        const ay = prev.y - point.y;
        const bx = next.x - point.x;
        const by = next.y - point.y;
        const length = Math.hypot(ax, ay) * Math.hypot(bx, by);
        if (!length) return 0;
        return (Math.acos(clamp((ax * bx + ay * by) / length, -1, 1)) * 180) / Math.PI;
    }

    /** Ordonne quatre points en [haut-gauche, haut-droit, bas-droit, bas-gauche]. */
    function orderQuad(points) {
        const cx = points.reduce((total, p) => total + p.x, 0) / 4;
        const cy = points.reduce((total, p) => total + p.y, 0) / 4;
        const ordered = points.slice().sort((a, b) => (
            Math.atan2(a.y - cy, a.x - cx) - Math.atan2(b.y - cy, b.x - cx)
        ));

        let direction = 0;
        for (let i = 0; i < 4; i++) {
            const a = ordered[i];
            const b = ordered[(i + 1) % 4];
            const c = ordered[(i + 2) % 4];
            const cross = (b.x - a.x) * (c.y - b.y) - (b.y - a.y) * (c.x - b.x);
            if (Math.abs(cross) < 1e-6) return null;
            const sign = cross > 0 ? 1 : -1;
            if (direction === 0) direction = sign;
            else if (direction !== sign) return null;   // point à l'intérieur du triangle formé par les trois autres
        }
        if (direction < 0) ordered.reverse();          // sens horaire à l'écran

        let start = 0;
        let best = Infinity;
        ordered.forEach((p, index) => {
            const sum = p.x + p.y;
            if (sum < best) { best = sum; start = index; }
        });
        return ordered.slice(start).concat(ordered.slice(0, start));
    }

    // --- Détection -----------------------------------------------------------

    function boxBlur3(gray, width, height) {
        const out = new Float32Array(gray.length);
        for (let y = 1; y < height - 1; y++) {
            const row = y * width;
            for (let x = 1; x < width - 1; x++) {
                const i = row + x;
                out[i] = (gray[i - width - 1] + gray[i - width] + gray[i - width + 1]
                    + gray[i - 1] + gray[i] + gray[i + 1]
                    + gray[i + width - 1] + gray[i + width] + gray[i + width + 1]) / 9;
            }
        }
        return out;
    }

    /** Support du contour : gradient moyen le long des quatre côtés. */
    function edgeSupport(quad, mag, width, height, floor, radius, uniformity) {
        let total = 0;
        let minimum = Infinity;
        for (let i = 0; i < 4; i++) {
            const a = quad[i];
            const b = quad[(i + 1) % 4];
            const length = dist(a, b);
            const steps = clamp(Math.round(length / 5), 10, 40);
            const dx = (b.x - a.x) / (length || 1);
            const dy = (b.y - a.y) / (length || 1);
            let sum = 0;
            for (let s = 0; s <= steps; s++) {
                const t = s / steps;
                const bx = a.x + (b.x - a.x) * t;
                const by = a.y + (b.y - a.y) * t;
                let peak = 0;
                // Recherche le long de la normale au côté, pour tolérer un léger décalage.
                for (let o = -radius; o <= radius; o++) {
                    const xx = Math.round(bx - dy * o);
                    const yy = Math.round(by + dx * o);
                    if (xx < 0 || xx >= width || yy < 0 || yy >= height) continue;
                    const value = mag[yy * width + xx];
                    if (value > peak) peak = value;
                }
                sum += peak;
            }
            const mean = sum / (steps + 1);
            total += mean;
            if (mean < minimum) minimum = mean;
        }
        const mean = total / 4;
        if (mean < floor || minimum < mean * uniformity) return null;
        return mean;
    }

    /**
     * Cherche le quadrilatère le plus probable dans une image réduite.
     * Retourne quatre coins normalisés (0–1) dans le sens horaire, ou null.
     */
    function findQuad(pixels, width, height, tuning, out) {
        const cfg = tuning ? Object.assign({}, TUNING, tuning) : TUNING;
        const total = width * height;
        let gray = new Float32Array(total);
        for (let i = 0, p = 0; i < total; i++, p += 4) {
            gray[i] = 0.299 * pixels[p] + 0.587 * pixels[p + 1] + 0.114 * pixels[p + 2];
        }
        gray = boxBlur3(gray, width, height);

        const gx = new Float32Array(total);
        const gy = new Float32Array(total);
        const mag = new Float32Array(total);
        let sum = 0;
        let sumSq = 0;
        let count = 0;
        for (let y = 1; y < height - 1; y++) {
            const row = y * width;
            for (let x = 1; x < width - 1; x++) {
                const i = row + x;
                const dx = (gray[i - width + 1] + 2 * gray[i + 1] + gray[i + width + 1])
                    - (gray[i - width - 1] + 2 * gray[i - 1] + gray[i + width - 1]);
                const dy = (gray[i + width - 1] + 2 * gray[i + width] + gray[i + width + 1])
                    - (gray[i - width - 1] + 2 * gray[i - width] + gray[i - width + 1]);
                const magnitude = Math.hypot(dx, dy);
                gx[i] = dx;
                gy[i] = dy;
                mag[i] = magnitude;
                sum += magnitude;
                sumSq += magnitude * magnitude;
                count += 1;
            }
        }
        if (!count) return null;
        const mean = sum / count;
        const deviation = Math.sqrt(Math.max(0, sumSq / count - mean * mean));
        const threshold = clamp(mean + cfg.thresholdGain * deviation, cfg.thresholdFloor, cfg.thresholdCap);
        const info = out || null;
        if (info) Object.assign(info, { mean, deviation, threshold });

        // Droites candidates : transformée de Hough sur les gradients marqués.
        const diag = Math.hypot(width, height);
        const bins = Math.max(120, Math.round(diag));
        const binSize = diag / bins;
        const STEPS = 180;
        const acc = cfg.weighted ? new Float32Array(STEPS * bins) : new Uint16Array(STEPS * bins);
        const win = cfg.peakWindow;
        let votes = 0;
        for (let y = 2; y < height - 2; y++) {
            for (let x = 2; x < width - 2; x++) {
                const i = y * width + x;
                const magnitude = mag[i];
                if (magnitude < threshold) continue;
                // Ne vote qu'au sommet de la crête de gradient (épaisseur ≈ 1 px).
                const nx = gx[i] / magnitude;
                const ny = gy[i] / magnitude;
                const px = x + Math.round(nx * cfg.ridge);
                const py = y + Math.round(ny * cfg.ridge);
                if (px >= 0 && px < width && py >= 0 && py < height && mag[py * width + px] > magnitude) continue;
                votes += 1;
                const weight = cfg.weighted ? Math.max(1, magnitude * cfg.weightScale) : 1;
                const base = Math.atan2(ny, nx);
                for (let k = 0; k < 2; k++) {
                    let angle = (base + (k * Math.PI) / 2) % Math.PI;
                    if (angle < 0) angle += Math.PI;
                    const ti = Math.min(STEPS - 1, Math.floor((angle * STEPS) / Math.PI));
                    const c = Math.cos(angle);
                    const s = Math.sin(angle);
                    const r = (x + 0.5) * c + (y + 0.5) * s;
                    const bi = Math.round((r + diag) / (2 * binSize));
                    if (bi < 0 || bi >= bins) continue;
                    acc[ti * bins + bi] += weight;
                }
            }
        }
        if (info) Object.assign(info, { votes });
        if (votes < cfg.minVotes) return null;

        const peaks = [];
        for (let t = 0; t < STEPS; t++) {
            for (let b = 0; b < bins; b++) {
                const value = acc[t * bins + b];
                if (value < cfg.peakMin) continue;
                let isPeak = true;
                for (let dt = -win; dt <= win && isPeak; dt++) {
                    const tt = t + dt;
                    if (tt < 0 || tt >= STEPS) continue;
                    for (let db = -win; db <= win; db++) {
                        const bb = b + db;
                        if (bb < 0 || bb >= bins) continue;
                        if ((dt !== 0 || db !== 0) && acc[tt * bins + bb] > value) { isPeak = false; break; }
                    }
                }
                if (!isPeak) continue;
                let support = 0;
                for (let dt = -win; dt <= win; dt++) {
                    const tt = t + dt;
                    if (tt < 0 || tt >= STEPS) continue;
                    for (let db = -win; db <= win; db++) {
                        const bb = b + db;
                        if (bb >= 0 && bb < bins) support += acc[tt * bins + bb];
                    }
                }
                const theta = ((t + 0.5) * Math.PI) / STEPS;
                peaks.push({
                    cos: Math.cos(theta),
                    sin: Math.sin(theta),
                    r: b * 2 * binSize - diag,
                    support,
                });
            }
        }
        peaks.sort((a, b) => b.support - a.support);

        // Orientation canonique : un même côté de pochette vote avec une normale
        // ou son opposée selon le sens du gradient, il faut donc normaliser le signe.
        for (const peak of peaks) {
            if (peak.cos < 0 || (peak.cos === 0 && peak.sin < 0)) {
                peak.cos = -peak.cos;
                peak.sin = -peak.sin;
                peak.r = -peak.r;
            }
        }
        const lines = [];
        for (const peak of peaks) {
            const duplicate = lines.some((line) => (
                Math.abs(line.cos * peak.sin - line.sin * peak.cos) < cfg.dupAngle
                && Math.abs(line.r - peak.r) < diag * cfg.dupDist
            ));
            if (duplicate) continue;
            lines.push(peak);
            if (lines.length === cfg.lineLimit) break;
        }
        if (info) Object.assign(info, { peaks: peaks.length, lines: lines.length, lineList: lines.slice(0, 8) });
        if (lines.length < 4) return null;

        // Coins candidats : intersections de droites d'orientations différentes.
        const margin = diag * cfg.cornerMargin;
        const corners = [];
        for (let i = 0; i < lines.length; i++) {
            for (let j = i + 1; j < lines.length; j++) {
                const a = lines[i];
                const b = lines[j];
                const determinant = a.cos * b.sin - a.sin * b.cos;
                if (Math.abs(determinant) < 0.5) continue;      // moins de 30°
                const x = (a.r * b.sin - b.r * a.sin) / determinant;
                const y = (a.cos * b.r - b.cos * a.r) / determinant;
                if (x < -margin || y < -margin || x > width + margin || y > height + margin) continue;
                corners.push({
                    x: clamp(x, 0, width - 1),
                    y: clamp(y, 0, height - 1),
                    strength: a.support + b.support,
                });
            }
        }
        if (corners.length < 4) return null;

        corners.sort((a, b) => b.strength - a.strength);
        const picked = [];
        const spread = diag * cfg.cornerSpread;
        for (const corner of corners) {
            if (picked.some((p) => Math.hypot(p.x - corner.x, p.y - corner.y) < spread)) continue;
            picked.push(corner);
            if (picked.length === cfg.cornerLimit) break;
        }
        if (info) Object.assign(info, { corners: corners.length, picked: picked.length });
        if (picked.length < 4) return null;

        const minArea = width * height * cfg.minAreaRatio;
        const minEdge = diag * cfg.minEdgeRatio;
        const floor = Math.max(cfg.supportMin, threshold * cfg.supportFactor);
        const rejected = { area: 0, angle: 0, support: 0 };
        const candidates = [];
        let best = null;
        for (let a = 0; a < picked.length - 3; a++) {
            for (let b = a + 1; b < picked.length - 2; b++) {
                for (let c = b + 1; c < picked.length - 1; c++) {
                    for (let d = c + 1; d < picked.length; d++) {
                        const quad = orderQuad([picked[a], picked[b], picked[c], picked[d]]);
                        if (!quad) continue;
                        const surface = polygonArea(quad);
                        if (surface < minArea) { rejected.area += 1; continue; }
                        let valid = true;
                        for (let i = 0; i < 4 && valid; i++) {
                            const prev = quad[(i + 3) % 4];
                            const next = quad[(i + 1) % 4];
                            const angle = cornerAngle(prev, quad[i], next);
                            if (angle < cfg.minAngle || angle > cfg.maxAngle) valid = false;
                            else if (dist(quad[i], next) < minEdge) valid = false;
                        }
                        if (!valid) { rejected.angle += 1; continue; }
                        const support = edgeSupport(quad, mag, width, height, floor, cfg.sideRadius, cfg.uniformity);
                        if (support === null) { rejected.support += 1; continue; }
                        const score = support * Math.pow(surface / (width * height), cfg.areaPower);
                        if (info) candidates.push({ quad, score, support, surface: surface / (width * height) });
                        if (!best || score > best.score) best = { quad, score, support, surface };
                    }
                }
            }
        }
        if (info) {
            candidates.sort((x, y) => y.score - x.score);
            Object.assign(info, {
                rejected,
                candidates: candidates.slice(0, 60).map((c) => ({
                    score: Math.round(c.score),
                    support: Math.round(c.support),
                    surface: +c.surface.toFixed(3),
                    quad: c.quad.map((p) => [+(p.x / width).toFixed(3), +(p.y / height).toFixed(3)]),
                })),
                best: best ? { score: best.score, support: best.support, surface: best.surface / (width * height) } : null,
            });
        }
        if (!best) return null;
        return best.quad.map((p) => ({
            x: clamp(p.x / width, 0, 1),
            y: clamp(p.y / height, 0, 1),
        }));
    }

    // --- Perspective ---------------------------------------------------------

    /** Résout un système linéaire carré par élimination de Gauss (pivot partiel). */
    function solveLinear(matrix, vector) {
        const n = vector.length;
        const rows = matrix.map((row, i) => Float64Array.from([...row, vector[i]]));
        for (let col = 0; col < n; col++) {
            let pivot = col;
            for (let row = col + 1; row < n; row++) {
                if (Math.abs(rows[row][col]) > Math.abs(rows[pivot][col])) pivot = row;
            }
            if (Math.abs(rows[pivot][col]) < 1e-9) return null;
            if (pivot !== col) { const swap = rows[pivot]; rows[pivot] = rows[col]; rows[col] = swap; }
            for (let row = col + 1; row < n; row++) {
                const factor = rows[row][col] / rows[col][col];
                for (let k = col; k <= n; k++) rows[row][k] -= factor * rows[col][k];
            }
        }
        const solution = new Float64Array(n);
        for (let row = n - 1; row >= 0; row--) {
            let total = rows[row][n];
            for (let k = row + 1; k < n; k++) total -= rows[row][k] * solution[k];
            solution[row] = total / rows[row][row];
        }
        return solution;
    }

    /**
     * Projette un carré de côté `side` sur le quadrilatère source.
     * Rendu par table de correspondance + ImageData : modèle de couleurs intact.
     */
    function warp(source, srcW, srcH, corners, side) {
        const dest = [
            [0, 0],
            [side, 0],
            [side, side],
            [0, side],
        ];
        const matrix = [];
        const vector = [];
        for (let i = 0; i < 4; i++) {
            const [x, y] = dest[i];
            const u = corners[i].x * srcW;
            const v = corners[i].y * srcH;
            matrix.push([x, y, 1, 0, 0, 0, -u * x, -u * y]);
            vector.push(u);
            matrix.push([0, 0, 0, x, y, 1, -v * x, -v * y]);
            vector.push(v);
        }
        const solution = solveLinear(matrix, vector);
        if (!solution) return null;
        const h = Array.from(solution);
        const fx = (x, y) => (h[0] * x + h[1] * y + h[2]) / (h[6] * x + h[7] * y + 1);
        const fy = (x, y) => (h[3] * x + h[4] * y + h[5]) / (h[6] * x + h[7] * y + 1);

        // Zone utile de la source : évite de transférer une image entière.
        let minX = srcW;
        let minY = srcH;
        let maxX = 0;
        let maxY = 0;
        for (const [x, y] of dest) {
            for (const [px, py] of [[0, 0], [4, 0], [0, 4], [4, 4]]) {
                const u = fx(x + px, y + py);
                const v = fy(x + px, y + py);
                if (!Number.isFinite(u) || !Number.isFinite(v)) return null;
                if (u < minX) minX = u;
                if (v < minY) minY = v;
                if (u > maxX) maxX = u;
                if (v > maxY) maxY = v;
            }
        }
        const x0 = clamp(Math.floor(minX) - 1, 0, srcW - 1);
        const y0 = clamp(Math.floor(minY) - 1, 0, srcH - 1);
        const x1 = clamp(Math.ceil(maxX) + 1, x0 + 1, srcW);
        const y1 = clamp(Math.ceil(maxY) + 1, y0 + 1, srcH);
        const cw = x1 - x0;
        const ch = y1 - y0;
        if (cw < 2 || ch < 2) return null;

        // Après homographie, px/py sont quasi linéaires : un agrandissement
        // limité (facteur k) avant échantillonnage bilinéaire suffit.
        const k = clamp(side / Math.max(cw, ch), 1, 8);
        const workW = Math.min(Math.round(cw * k), 4096);
        const workH = Math.min(Math.round(ch * k), 4096);
        const work = document.createElement('canvas');
        work.width = workW;
        work.height = workH;
        const workCtx = work.getContext('2d', { willReadFrequently: true });
        if (!workCtx) return null;
        workCtx.drawImage(source, x0, y0, cw, ch, 0, 0, workW, workH);
        const src = workCtx.getImageData(0, 0, workW, workH);
        const data = src.data;
        work.width = 0;
        work.height = 0;
        const maxXIndex = workW - 1;
        const maxYIndex = workH - 1;
        const kx = workW / cw;
        const ky = workH / ch;

        const out = document.createElement('canvas');
        out.width = side;
        out.height = side;
        const outCtx = out.getContext('2d');
        if (!outCtx) return null;
        const image = outCtx.createImageData(side, side);
        const pixels = image.data;

        for (let y = 0; y < side; y++) {
            for (let x = 0; x < side; x++) {
                const u = fx(x + 0.5, y + 0.5);
                const v = fy(x + 0.5, y + 0.5);
                // Coordonnées dans la copie agrandie ; -0.5 pour centrer les pixels.
                let sx = (u - x0) * kx - 0.5;
                let sy = (v - y0) * ky - 0.5;
                if (sx < 0) sx = 0; else if (sx > maxXIndex) sx = maxXIndex;
                if (sy < 0) sy = 0; else if (sy > maxYIndex) sy = maxYIndex;
                const ix = sx | 0;
                const iy = sy | 0;
                const dx = sx - ix;
                const dy = sy - iy;
                const ix1 = ix < maxXIndex ? ix + 1 : ix;
                const iy1 = iy < maxYIndex ? iy + 1 : iy;
                const i00 = (iy * workW + ix) * 4;
                const i10 = (iy * workW + ix1) * 4;
                const i01 = (iy1 * workW + ix) * 4;
                const i11 = (iy1 * workW + ix1) * 4;
                const w00 = (1 - dx) * (1 - dy);
                const w10 = dx * (1 - dy);
                const w01 = (1 - dx) * dy;
                const w11 = dx * dy;
                const o = (y * side + x) * 4;
                pixels[o] = data[i00] * w00 + data[i10] * w10 + data[i01] * w01 + data[i11] * w11 + 0.5;
                pixels[o + 1] = data[i00 + 1] * w00 + data[i10 + 1] * w10 + data[i01 + 1] * w01 + data[i11 + 1] * w11 + 0.5;
                pixels[o + 2] = data[i00 + 2] * w00 + data[i10 + 2] * w10 + data[i01 + 2] * w01 + data[i11 + 2] * w11 + 0.5;
                pixels[o + 3] = 255;
            }
        }
        outCtx.putImageData(image, 0, 0);
        return out;
    }

    // --- Décodage ------------------------------------------------------------

    async function decodeImage(file) {
        if (typeof createImageBitmap === 'function') {
            try {
                const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
                return { image: bitmap, width: bitmap.width, height: bitmap.height, release: () => bitmap.close() };
            } catch { /* option non prise en charge : nouvel essai ci-dessous */ }
            try {
                const bitmap = await createImageBitmap(file);
                return { image: bitmap, width: bitmap.width, height: bitmap.height, release: () => bitmap.close() };
            } catch { /* repli sur <img> */ }
        }
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.decoding = 'async';
        try {
            await new Promise((resolve, reject) => {
                img.onload = resolve;
                img.onerror = () => reject(new Error('Image illisible'));
                img.src = url;
            });
        } catch (error) {
            URL.revokeObjectURL(url);
            throw error;
        }
        // L'URL est révoquée avec la session : Safari en a encore besoin pour redessiner l'image.
        return { image: img, width: img.naturalWidth, height: img.naturalHeight, release: () => URL.revokeObjectURL(url) };
    }

    function reducedCanvas(source, width, height, maxEdge) {
        const scale = Math.min(1, maxEdge / Math.max(width, height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        return canvas;
    }

    /** Détection sur une image réduite ; retourne les coins normalisés ou null. */
    function detectQuad(source, width, height, tuning, out) {
        const cfg = tuning ? Object.assign({}, TUNING, tuning) : TUNING;
        const canvas = reducedCanvas(source, width, height, cfg.detectEdge);
        try {
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            const frame = ctx.getImageData(0, 0, canvas.width, canvas.height);
            return findQuad(frame.data, canvas.width, canvas.height, tuning, out);
        } catch {
            return null;
        } finally {
            canvas.width = 0;
            canvas.height = 0;
        }
    }

    // --- Session -------------------------------------------------------------

    function cornerPx(index) {
        const s = session;
        const corner = s.corners[index];
        return {
            x: s.ox + corner.x * s.width * s.scale,
            y: s.oy + corner.y * s.height * s.scale,
        };
    }

    function span() {
        const s = session;
        const points = s.corners.map((c) => ({ x: c.x * s.width, y: c.y * s.height }));
        return (dist(points[0], points[1]) + dist(points[1], points[2])
            + dist(points[2], points[3]) + dist(points[3], points[0])) / 4;
    }

    function quadInPixels() {
        const s = session;
        return orderQuad(s.corners.map((c) => ({ x: c.x * s.width, y: c.y * s.height })));
    }

    function normalizedQuad() {
        const s = session;
        const quad = quadInPixels();
        if (!quad) return null;
        return quad.map((p) => ({ x: p.x / s.width, y: p.y / s.height }));
    }

    function validQuad() {
        const s = session;
        if (!s) return false;
        const quad = quadInPixels();
        if (!quad) return false;
        const minEdge = Math.min(s.width, s.height) * 0.06;
        for (let i = 0; i < 4; i++) {
            const prev = quad[(i + 3) % 4];
            const next = quad[(i + 1) % 4];
            const angle = cornerAngle(prev, quad[i], next);
            if (angle < 35 || angle > 145) return false;
            if (dist(quad[i], next) < minEdge) return false;
        }
        return true;
    }

    function accentColor() {
        const value = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
        return value || '#a34a28';
    }

    // --- Interface -----------------------------------------------------------

    function ensureUi() {
        if (ui) return ui;
        const dialog = document.createElement('dialog');
        dialog.className = 'sheet crop';
        dialog.innerHTML = `
            <div class="sheet-head">
                <h2>Cadrer la pochette</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body crop-body">
                <div class="crop-stage">
                    <canvas class="crop-view"></canvas>
                    <canvas class="crop-loupe" width="${LOUPE_SIZE * 2}" height="${LOUPE_SIZE * 2}" hidden></canvas>
                </div>
                <div class="crop-foot">
                    <canvas class="crop-thumb" width="${PREVIEW_SIZE}" height="${PREVIEW_SIZE}"></canvas>
                    <p class="crop-hint" id="crop-hint"></p>
                </div>
                <div class="actions">
                    <button type="button" class="ghost" data-crop="retake">Reprendre</button>
                    <button type="button" class="ghost" data-crop="original">Sans recadrage</button>
                    <button type="button" class="primary" data-crop="crop">Valider</button>
                </div>
            </div>
        `;
        document.body.appendChild(dialog);

        const view = dialog.querySelector('.crop-view');
        const loupe = dialog.querySelector('.crop-loupe');
        const thumb = dialog.querySelector('.crop-thumb');
        ui = {
            dialog,
            stage: dialog.querySelector('.crop-stage'),
            view,
            viewCtx: view.getContext('2d'),
            loupe,
            loupeCtx: loupe.getContext('2d'),
            thumb,
            thumbCtx: thumb.getContext('2d'),
            hint: dialog.querySelector('#crop-hint'),
            apply: dialog.querySelector('[data-crop="crop"]'),
        };

        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            settle({ action: 'cancel' });
        });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) settle({ action: 'cancel' });
        });
        dialog.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                settle({ action: 'cancel' });
            }
        });
        dialog.querySelector('[data-close]').addEventListener('click', () => settle({ action: 'cancel' }));
        dialog.querySelectorAll('[data-crop]').forEach((button) => {
            button.addEventListener('click', () => choose(button.dataset.crop));
        });

        view.addEventListener('pointerdown', onPointerDown);
        view.addEventListener('pointermove', onPointerMove);
        view.addEventListener('pointerup', onPointerUp);
        view.addEventListener('pointercancel', onPointerUp);
        window.addEventListener('resize', () => { if (session) relayout(); });
        if ('ResizeObserver' in window) {
            new ResizeObserver(() => { if (session) relayout(); }).observe(ui.stage);
        }
        return ui;
    }

    function relayout() {
        const s = session;
        if (!s || !ui) return;
        const rect = ui.stage.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        const cw = Math.max(1, Math.round(rect.width * ratio));
        const ch = Math.max(1, Math.round(rect.height * ratio));
        if (ui.view.width !== cw) ui.view.width = cw;
        if (ui.view.height !== ch) ui.view.height = ch;
        const scale = Math.min(cw / s.width, ch / s.height);
        s.scale = scale;
        s.ox = (cw - s.width * scale) / 2;
        s.oy = (ch - s.height * scale) / 2;
        s.ratio = cw / rect.width;
        drawAdjust();
    }

    function drawAdjust() {
        const s = session;
        const ctx = ui.viewCtx;
        if (!s || !ctx) return;
        const width = ui.view.width;
        const height = ui.view.height;
        if (!width || !height) return;

        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, width, height);
        ctx.fillStyle = '#171512';
        ctx.fillRect(0, 0, width, height);
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(s.source, s.ox, s.oy, s.width * s.scale, s.height * s.scale);

        const points = [0, 1, 2, 3].map(cornerPx);

        // Zone hors pochette assombrie (evenodd).
        ctx.beginPath();
        ctx.rect(0, 0, width, height);
        points.forEach((p, index) => (index === 0 ? ctx.moveTo(p.x, p.y) : ctx.lineTo(p.x, p.y)));
        ctx.closePath();
        ctx.fillStyle = 'rgba(18, 16, 14, .56)';
        ctx.fill('evenodd');

        // Contour : liseré sombre puis trait clair pour rester lisible sur toute photo.
        ctx.beginPath();
        points.forEach((p, index) => (index === 0 ? ctx.moveTo(p.x, p.y) : ctx.lineTo(p.x, p.y)));
        ctx.closePath();
        ctx.lineJoin = 'round';
        ctx.lineWidth = 4.5 * s.ratio;
        ctx.strokeStyle = 'rgba(0, 0, 0, .45)';
        ctx.stroke();
        ctx.lineWidth = 2 * s.ratio;
        ctx.strokeStyle = '#ffffff';
        ctx.stroke();

        // Poignées : pastilles de 22 px CSS, zone de préhension tactile plus large
        // (voir TOUCH_RADIUS dans onPointerDown).
        const radius = 11 * s.ratio;
        for (let i = 0; i < 4; i++) {
            const p = points[i];
            const active = i === s.drag;
            ctx.beginPath();
            ctx.arc(p.x, p.y, (active ? radius + 2 : radius) + 2 * s.ratio, 0, Math.PI * 2);
            ctx.fillStyle = 'rgba(0, 0, 0, .4)';
            ctx.fill();
            ctx.beginPath();
            ctx.arc(p.x, p.y, active ? radius + 2 * s.ratio : radius, 0, Math.PI * 2);
            ctx.fillStyle = active ? s.accent : '#ffffff';
            ctx.fill();
            ctx.beginPath();
            ctx.arc(p.x, p.y, 4 * s.ratio, 0, Math.PI * 2);
            ctx.fillStyle = active ? '#ffffff' : s.accent;
            ctx.fill();
        }

        if (s.drag >= 0) drawLoupe(points[s.drag]);
        else ui.loupe.hidden = true;
    }

    function drawLoupe(point) {
        const s = session;
        const canvas = ui.loupe;
        const ctx = ui.loupeCtx;
        const size = canvas.width;                  // canvas interne (2× la taille CSS)
        const zoom = s.scale * s.ratio * LOUPE_ZOOM;
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, size, size);
        ctx.fillStyle = '#171512';
        ctx.fillRect(0, 0, size, size);
        ctx.imageSmoothingQuality = 'high';
        ctx.save();
        ctx.beginPath();
        ctx.rect(0, 0, size, size);
        ctx.clip();
        ctx.translate(size / 2, size / 2);
        ctx.scale(0.5, 0.5);
        ctx.drawImage(
            s.source,
            s.ox - point.x * zoom, s.oy - point.y * zoom,
            s.width * zoom, s.height * zoom,
        );
        ctx.restore();
        ctx.strokeStyle = s.accent;
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.moveTo(size / 2 - 14, size / 2);
        ctx.lineTo(size / 2 + 14, size / 2);
        ctx.moveTo(size / 2, size / 2 - 14);
        ctx.lineTo(size / 2, size / 2 + 14);
        ctx.stroke();
        ctx.beginPath();
        ctx.arc(size / 2, size / 2, 12, 0, Math.PI * 2);
        ctx.strokeStyle = 'rgba(255, 255, 255, .85)';
        ctx.lineWidth = 2;
        ctx.stroke();

        // Position : au-dessus du doigt pour rester visible pendant le déplacement.
        const rect = ui.stage.getBoundingClientRect();
        const half = LOUPE_SIZE / 2;
        const x = clamp((point.x / s.ratio) - half, 4, Math.max(4, rect.width - LOUPE_SIZE - 4));
        let y = (point.y / s.ratio) - LOUPE_SIZE - 26;
        if (y < 6) y = (point.y / s.ratio) + 26;
        y = clamp(y, 6, Math.max(6, rect.height - LOUPE_SIZE - 6));
        canvas.style.left = `${x}px`;
        canvas.style.top = `${y}px`;
        canvas.hidden = false;
    }

    function updatePreview() {
        const s = session;
        if (!s || !ui) return;
        const ctx = ui.thumbCtx;
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, PREVIEW_SIZE, PREVIEW_SIZE);
        const quad = normalizedQuad();
        if (!quad) return;
        const side = clamp(Math.round(span()), 48, PREVIEW_SIZE);
        const thumb = warp(s.source, s.width, s.height, quad, side);
        if (!thumb) return;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(thumb, 0, 0, PREVIEW_SIZE, PREVIEW_SIZE);
        thumb.width = 0;
        thumb.height = 0;
    }

    function updateHint() {
        const s = session;
        if (!s) return;
        const ok = validQuad();
        ui.apply.disabled = !ok || s.busy;
        if (!ok) {
            ui.hint.textContent = 'Cadrage trop déformé : rapprochez les coins des angles de la pochette.';
        } else if (s.auto) {
            ui.hint.textContent = 'Déplacez les coins si le contour est imprécis.';
        } else {
            ui.hint.textContent = 'Cadrage manuel : placez les quatre coins sur la pochette.';
        }
    }

    function pointerPosition(event) {
        const rect = ui.view.getBoundingClientRect();
        return {
            x: (event.clientX - rect.left) * session.ratio,
            y: (event.clientY - rect.top) * session.ratio,
        };
    }

    function onPointerDown(event) {
        const s = session;
        if (!s || s.busy || s.drag >= 0) return;
        event.preventDefault();
        const position = pointerPosition(event);
        let nearest = -1;
        let best = Infinity;
        for (let i = 0; i < 4; i++) {
            const corner = cornerPx(i);
            const distance = Math.hypot(corner.x - position.x, corner.y - position.y);
            if (distance <= TOUCH_RADIUS * s.ratio && distance < best) {
                best = distance;
                nearest = i;
            }
        }
        if (nearest < 0) return;
        s.drag = nearest;
        s.pointerId = event.pointerId;
        s.grab = { x: position.x, y: position.y };
        s.origin = { x: s.corners[nearest].x, y: s.corners[nearest].y };
        if (ui.view.setPointerCapture) ui.view.setPointerCapture(event.pointerId);
        drawAdjust();
    }

    function onPointerMove(event) {
        const s = session;
        if (!s || s.drag < 0 || event.pointerId !== s.pointerId) return;
        event.preventDefault();
        const position = pointerPosition(event);
        const dx = (position.x - s.grab.x) / (s.width * s.scale);
        const dy = (position.y - s.grab.y) / (s.height * s.scale);
        s.corners[s.drag].x = clamp(s.origin.x + dx, 0, 1);
        s.corners[s.drag].y = clamp(s.origin.y + dy, 0, 1);
        drawAdjust();
    }

    function onPointerUp(event) {
        const s = session;
        if (!s || s.drag < 0 || event.pointerId !== s.pointerId) return;
        s.drag = -1;
        s.pointerId = null;
        drawAdjust();
        updateHint();
        updatePreview();
    }

    async function exportCrop() {
        const s = session;
        if (!s) return null;
        const quad = normalizedQuad();
        if (!quad) return null;
        const side = clamp(Math.round(span()), OUTPUT_MIN, OUTPUT_MAX);
        const canvas = warp(s.source, s.width, s.height, quad, side);
        if (!canvas) return null;
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
        canvas.width = 0;
        canvas.height = 0;
        if (!blob) return null;
        const name = String(s.file.name || 'photo').replace(/\.[^.]+$/, '') || 'photo';
        try {
            return new File([blob], `${name}-pochette.jpg`, { type: 'image/jpeg', lastModified: Date.now() });
        } catch {
            const file = new Blob([blob], { type: 'image/jpeg' });
            file.name = `${name}-pochette.jpg`;
            return file;
        }
    }

    async function choose(action) {
        const s = session;
        if (!s || s.busy) return;
        if (action === 'crop') {
            if (!validQuad()) return;
            s.busy = true;
            updateHint();
            const file = await exportCrop();
            s.busy = false;
            settle({ action: file ? 'crop' : 'original', file: file || s.file });
            return;
        }
        if (action === 'original') {
            settle({ action: 'original', file: s.file });
            return;
        }
        settle({ action: action === 'retake' ? 'retake' : 'cancel' });
    }

    /** Ferme la feuille et libère tout ce qui a été alloué pour ce recadrage. */
    function settle(result) {
        const current = session;
        const resolve = resolver;
        session = null;
        resolver = null;
        if (ui) {
            ui.loupe.hidden = true;
            if (ui.dialog.open) ui.dialog.close();
            ui.view.width = 0;
            ui.view.height = 0;
            ui.thumbCtx.setTransform(1, 0, 0, 1, 0, 0);
            ui.thumbCtx.clearRect(0, 0, PREVIEW_SIZE, PREVIEW_SIZE);
        }
        if (current) {
            current.corners = null;
            if (current.release) current.release();
            current.source = null;
        }
        if (resolve) resolve(result);
    }

    /** Ouvre le recadrage ; résout par { action, file }. */
    async function open(file) {
        if (session) return { action: 'original', file };
        let decoded;
        try {
            decoded = await decodeImage(file);
        } catch {
            return { action: 'original', file };
        }
        if (!decoded.width || !decoded.height) {
            if (decoded.release) decoded.release();
            return { action: 'original', file };
        }

        let corners = detectQuad(decoded.image, decoded.width, decoded.height);
        const auto = Boolean(corners);
        if (!corners) {
            corners = [{ x: 0.04, y: 0.04 }, { x: 0.96, y: 0.04 }, { x: 0.96, y: 0.96 }, { x: 0.04, y: 0.96 }];
        }

        ensureUi();
        session = {
            file,
            source: decoded.image,
            release: decoded.release,
            width: decoded.width,
            height: decoded.height,
            corners: corners.map((c) => ({ x: c.x, y: c.y })),
            auto,
            scale: 1,
            ox: 0,
            oy: 0,
            ratio: 1,
            drag: -1,
            pointerId: null,
            grab: { x: 0, y: 0 },
            origin: { x: 0, y: 0 },
            accent: accentColor(),
            busy: false,
        };

        ui.dialog.showModal();
        relayout();
        updateHint();
        updatePreview();

        return new Promise((resolve) => { resolver = resolve; });
    }

    function withImage(file, run) {
        return decodeImage(file).then((decoded) => {
            try {
                return run(decoded.image, decoded.width, decoded.height);
            } finally {
                if (decoded.release) decoded.release();
            }
        });
    }

    window.VinyleCrop = {
        open,
        /** Exposé pour les tests : détection seule, sans interface. */
        detect: (file) => withImage(file, (image, width, height) => detectQuad(image, width, height, override)),
        _tune: (tuning) => { override = tuning || null; },
        _inspect: (file) => withImage(file, (image, width, height) => {
            const info = {};
            const quad = detectQuad(image, width, height, override, info);
            return { quad, info };
        }),
    };
})();
