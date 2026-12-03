/* Health Check - QR Code model 2 encoder (byte mode, ECC L/M/Q/H, versions 1-40) + SVG rendering with an animated sweep.
 * Pure and dependency free; adapted from the author's Paperflow encoder (AGPL). Used for the Android pairing code. */
(function (root) {
  'use strict';
  var QR = {};
  // per version 1..40: [ec codewords per block, blocks g1, data codewords g1, blocks g2, data codewords g2]
  var BLOCKS = {
    L: [[7,1,19,0,0],[10,1,34,0,0],[15,1,55,0,0],[20,1,80,0,0],[26,1,108,0,0],[18,2,68,0,0],[20,2,78,0,0],[24,2,97,0,0],[30,2,116,0,0],[18,2,68,2,69],[20,4,81,0,0],[24,2,92,2,93],[26,4,107,0,0],[30,3,115,1,116],[22,5,87,1,88],[24,5,98,1,99],[28,1,107,5,108],[30,5,120,1,121],[28,3,113,4,114],[28,3,107,5,108],[28,4,116,4,117],[28,2,111,7,112],[30,4,121,5,122],[30,6,117,4,118],[26,8,106,4,107],[28,10,114,2,115],[30,8,122,4,123],[30,3,117,10,118],[30,7,116,7,117],[30,5,115,10,116],[30,13,115,3,116],[30,17,115,0,0],[30,17,115,1,116],[30,13,115,6,116],[30,12,121,7,122],[30,6,121,14,122],[30,17,122,4,123],[30,4,122,18,123],[30,20,117,4,118],[30,19,118,6,119]],
    M: [[10,1,16,0,0],[16,1,28,0,0],[26,1,44,0,0],[18,2,32,0,0],[24,2,43,0,0],[16,4,27,0,0],[18,4,31,0,0],[22,2,38,2,39],[22,3,36,2,37],[26,4,43,1,44],[30,1,50,4,51],[22,6,36,2,37],[22,8,37,1,38],[24,4,40,5,41],[24,5,41,5,42],[28,7,45,3,46],[28,10,46,1,47],[26,9,43,4,44],[26,3,44,11,45],[26,3,41,13,42],[26,17,42,0,0],[28,17,46,0,0],[28,4,47,14,48],[28,6,45,14,46],[28,8,47,13,48],[28,19,46,4,47],[28,22,45,3,46],[28,3,45,23,46],[28,21,45,7,46],[28,19,47,10,48],[28,2,46,29,47],[28,10,46,23,47],[28,14,46,21,47],[28,14,46,23,47],[28,12,47,26,48],[28,6,47,34,48],[28,29,46,14,47],[28,13,46,32,47],[28,40,47,7,48],[28,18,47,31,48]],
    Q: [[13,1,13,0,0],[22,1,22,0,0],[18,2,17,0,0],[26,2,24,0,0],[18,2,15,2,16],[24,4,19,0,0],[18,2,14,4,15],[22,4,18,2,19],[20,4,16,4,17],[24,6,19,2,20],[28,4,22,4,23],[26,4,20,6,21],[24,8,20,4,21],[20,11,16,5,17],[30,5,24,7,25],[24,15,19,2,20],[28,1,22,15,23],[28,17,22,1,23],[26,17,21,4,22],[30,15,24,5,25],[28,17,22,6,23],[30,7,24,16,25],[30,11,24,14,25],[30,11,24,16,25],[30,7,24,22,25],[28,28,22,6,23],[30,8,23,26,24],[30,4,24,31,25],[30,1,23,37,24],[30,15,24,25,25],[30,42,24,1,25],[30,10,24,35,25],[30,29,24,19,25],[30,44,24,7,25],[30,39,24,14,25],[30,46,24,10,25],[30,49,24,10,25],[30,48,24,14,25],[30,43,24,22,25],[30,34,24,34,25]],
    H: [[17,1,9,0,0],[28,1,16,0,0],[22,2,13,0,0],[16,4,9,0,0],[22,2,11,2,12],[28,4,15,0,0],[26,4,13,1,14],[26,4,14,2,15],[24,4,12,4,13],[28,6,15,2,16],[24,3,12,8,13],[28,7,14,4,15],[22,12,11,4,12],[24,11,12,5,13],[24,11,12,7,13],[30,3,15,13,16],[28,2,14,17,15],[28,2,14,19,15],[26,9,13,16,14],[28,15,15,10,16],[30,19,16,6,17],[24,34,13,0,0],[30,16,15,14,16],[30,30,16,2,17],[30,22,15,13,16],[30,33,16,4,17],[30,12,15,28,16],[30,11,15,31,16],[30,19,15,26,16],[30,23,15,25,16],[30,23,15,28,16],[30,19,15,35,16],[30,11,15,46,16],[30,59,16,1,17],[30,22,15,41,16],[30,2,15,64,16],[30,24,15,46,16],[30,42,15,32,16],[30,10,15,67,16],[30,20,15,61,16]]
  };
  var EC_BITS = { L: 1, M: 0, Q: 3, H: 2 };

  var EXP = new Array(512), LOG = new Array(256);
  (function () {
    var x = 1, i;
    for (i = 0; i < 255; i++) { EXP[i] = x; LOG[x] = i; x <<= 1; if (x & 0x100) { x ^= 0x11D; } }
    for (i = 255; i < 512; i++) { EXP[i] = EXP[i - 255]; }
  })();
  function mul(a, b) { return a === 0 || b === 0 ? 0 : EXP[LOG[a] + LOG[b]]; }

  function utf8(s) {
    if (typeof s !== 'string') { return Array.prototype.slice.call(s); }
    if (typeof TextEncoder !== 'undefined') { return Array.prototype.slice.call(new TextEncoder().encode(s)); }
    return unescape(encodeURIComponent(s)).split('').map(function (c) { return c.charCodeAt(0); });
  }

  QR.dataCodewords = function (version, ecc) {
    var b = BLOCKS[ecc || 'M'][version - 1];
    return b[1] * b[2] + b[3] * b[4];
  };
  QR.capacity = function (version, ecc) {
    return Math.floor((QR.dataCodewords(version, ecc) * 8 - 4 - (version < 10 ? 8 : 16)) / 8);
  };

  function dataBytes(bytes, version, ecc) {
    var bits = [];
    function push(val, n) { for (var i = n - 1; i >= 0; i--) { bits.push((val >>> i) & 1); } }
    push(4, 4);
    push(bytes.length, version < 10 ? 8 : 16);
    bytes.forEach(function (b) { push(b, 8); });
    var cap = QR.dataCodewords(version, ecc) * 8;
    push(0, Math.min(4, cap - bits.length));
    push(0, (8 - bits.length % 8) % 8);
    var out = [];
    for (var i = 0; i < bits.length; i += 8) {
      var v = 0;
      for (var j = 0; j < 8; j++) { v = (v << 1) | bits[i + j]; }
      out.push(v);
    }
    for (var pad = 0xEC; out.length < cap / 8; pad ^= 0xEC ^ 0x11) { out.push(pad); }
    return out;
  }

  function generator(n) {
    var g = [1];
    for (var i = 0; i < n; i++) {
      var next = new Array(g.length + 1).fill(0);
      for (var j = 0; j < g.length; j++) { next[j] ^= g[j]; next[j + 1] ^= mul(g[j], EXP[i]); }
      g = next;
    }
    return g.slice(1);
  }

  QR.rsRemainder = function (data, n) {
    var gen = generator(n), rem = new Array(n).fill(0);
    data.forEach(function (b) {
      var f = b ^ rem.shift();
      rem.push(0);
      for (var i = 0; i < n; i++) { rem[i] ^= mul(gen[i], f); }
    });
    return rem;
  };

  function addEcc(data, version, ecc) {
    var b = BLOCKS[ecc][version - 1], ecLen = b[0], blocks = [], ecs = [], pos = 0, i, k;
    for (i = 0; i < b[1] + b[3]; i++) {
      var len = i < b[1] ? b[2] : b[4], blk = data.slice(pos, pos + len);
      pos += len;
      blocks.push(blk);
      ecs.push(QR.rsRemainder(blk, ecLen));
    }
    var out = [];
    for (i = 0; i < Math.max(b[2], b[4]); i++) { for (k = 0; k < blocks.length; k++) { if (i < blocks[k].length) { out.push(blocks[k][i]); } } }
    for (i = 0; i < ecLen; i++) { for (k = 0; k < ecs.length; k++) { out.push(ecs[k][i]); } }
    return out;
  }

  QR.alignment = function (version) {
    if (version === 1) { return []; }
    var num = Math.floor(version / 7) + 2, size = version * 4 + 17;
    var step = version === 32 ? 26 : Math.floor((version * 4 + num * 2 + 1) / (num * 2 - 2)) * 2;
    var out = [];
    for (var i = 0, p = size - 7; i < num - 1; i++, p -= step) { out.unshift(p); }
    out.unshift(6);
    return out;
  };

  function grid(size, v) { var g = []; for (var i = 0; i < size; i++) { g.push(new Array(size).fill(v)); } return g; }

  function functionPatterns(version) {
    var size = version * 4 + 17, m = grid(size, 0), fn = grid(size, false), i, j, dx, dy;
    function set(x, y, v) { m[y][x] = v; fn[y][x] = true; }
    for (i = 0; i < size; i++) { set(6, i, i % 2 === 0 ? 1 : 0); set(i, 6, i % 2 === 0 ? 1 : 0); }
    [[3, 3], [size - 4, 3], [3, size - 4]].forEach(function (c) {
      for (dy = -4; dy <= 4; dy++) {
        for (dx = -4; dx <= 4; dx++) {
          var x = c[0] + dx, y = c[1] + dy;
          if (x >= 0 && x < size && y >= 0 && y < size) { var d = Math.max(Math.abs(dx), Math.abs(dy)); set(x, y, d !== 2 && d !== 4 ? 1 : 0); }
        }
      }
    });
    var al = QR.alignment(version), n = al.length;
    for (i = 0; i < n; i++) {
      for (j = 0; j < n; j++) {
        if ((i === 0 && j === 0) || (i === 0 && j === n - 1) || (i === n - 1 && j === 0)) { continue; }
        for (dy = -2; dy <= 2; dy++) { for (dx = -2; dx <= 2; dx++) { set(al[i] + dx, al[j] + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1 ? 1 : 0); } }
      }
    }
    for (i = 0; i < 9; i++) { fn[8][i] = fn[i][8] = true; }
    for (i = 0; i < 8; i++) { fn[8][size - 1 - i] = fn[size - 1 - i][8] = true; }
    set(8, size - 8, 1);
    if (version >= 7) {
      var rem = version;
      for (i = 0; i < 12; i++) { rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25); }
      var bits = (version << 12) | rem;
      for (i = 0; i < 18; i++) {
        var bit = (bits >>> i) & 1, a = size - 11 + i % 3, b = Math.floor(i / 3);
        set(a, b, bit); set(b, a, bit);
      }
    }
    return [m, fn];
  }

  function placeData(m, fn, cw) {
    var size = m.length, i = 0, total = cw.length * 8;
    for (var right = size - 1; right >= 1; right -= 2) {
      if (right === 6) { right = 5; }
      for (var vert = 0; vert < size; vert++) {
        for (var j = 0; j < 2; j++) {
          var x = right - j, up = ((right + 1) & 2) === 0, y = up ? size - 1 - vert : vert;
          if (!fn[y][x] && i < total) { m[y][x] = (cw[i >>> 3] >>> (7 - (i & 7))) & 1; i++; }
        }
      }
    }
    return m;
  }

  QR.maskBit = function (mask, y, x) {
    switch (mask) {
      case 0: return (y + x) % 2 === 0;
      case 1: return y % 2 === 0;
      case 2: return x % 3 === 0;
      case 3: return (y + x) % 3 === 0;
      case 4: return (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0;
      case 5: return (y * x) % 2 + (y * x) % 3 === 0;
      case 6: return ((y * x) % 2 + (y * x) % 3) % 2 === 0;
      default: return ((y + x) % 2 + (y * x) % 3) % 2 === 0;
    }
  };

  function drawFormat(m, ecc, mask) {
    var size = m.length, data = (EC_BITS[ecc] << 3) | mask, rem = data, i;
    for (i = 0; i < 10; i++) { rem = (rem << 1) ^ ((rem >>> 9) * 0x537); }
    var bits = ((data << 10) | rem) ^ 0x5412;
    function bit(k) { return (bits >>> k) & 1; }
    for (i = 0; i <= 5; i++) { m[i][8] = bit(i); }
    m[7][8] = bit(6); m[8][8] = bit(7); m[8][7] = bit(8);
    for (i = 9; i < 15; i++) { m[8][14 - i] = bit(i); }
    for (i = 0; i < 8; i++) { m[8][size - 1 - i] = bit(i); }
    for (i = 8; i < 15; i++) { m[size - 15 + i][8] = bit(i); }
    m[size - 8][8] = 1;
  }

  QR.penalty = function (m) {
    var size = m.length, p = 0, dark = 0, a, b, x, y;
    var P1 = '10111010000', P2 = '00001011101';
    for (var pass = 0; pass < 2; pass++) {
      for (a = 0; a < size; a++) {
        var line = '';
        for (b = 0; b < size; b++) { line += pass === 0 ? m[a][b] : m[b][a]; }
        var run = 1;
        for (b = 1; b <= size; b++) {
          if (b < size && line[b] === line[b - 1]) { run++; } else { if (run >= 5) { p += 3 + run - 5; } run = 1; }
        }
        for (b = 0; b + 11 <= size; b++) { var seg = line.substr(b, 11); if (seg === P1 || seg === P2) { p += 40; } }
      }
    }
    for (y = 0; y < size; y++) {
      for (x = 0; x < size; x++) {
        var c = m[y][x];
        dark += c;
        if (y + 1 < size && x + 1 < size && c === m[y][x + 1] && c === m[y + 1][x] && c === m[y + 1][x + 1]) { p += 3; }
      }
    }
    var total = size * size;
    return p + 10 * Math.floor(Math.abs(dark * 100 - total * 50) / (total * 5));
  };

  /** text (UTF-8) or byte array -> {version, ecc, mask, size, modules[y][x] (1 = dark)}; throws when too long */
  QR.encode = function (data, ecc, minVersion, maxVersion, mask) {
    ecc = String(ecc || 'M').toUpperCase();
    if (!BLOCKS[ecc]) { throw new Error('ecc must be L, M, Q or H'); }
    var bytes = utf8(data), version = 0, v;
    for (v = Math.max(1, minVersion || 1); v <= Math.min(40, maxVersion || 40); v++) { if (bytes.length <= QR.capacity(v, ecc)) { version = v; break; } }
    if (!version) { throw new Error('data too long: ' + bytes.length + ' bytes'); }
    var cw = addEcc(dataBytes(bytes, version, ecc), version, ecc);
    var fp = functionPatterns(version), fn = fp[1], base = placeData(fp[0], fn, cw);
    var best = null, bestP = Infinity, masks = mask == null ? [0, 1, 2, 3, 4, 5, 6, 7] : [mask];
    masks.forEach(function (mk) {
      var m = base.map(function (row, y) { return row.map(function (c, x) { return !fn[y][x] && QR.maskBit(mk, y, x) ? c ^ 1 : c; }); });
      drawFormat(m, ecc, mk);
      var pen = mask == null ? QR.penalty(m) : 0;
      if (pen < bestP) { bestP = pen; best = { version: version, ecc: ecc, mask: mk, size: m.length, modules: m }; }
    });
    return best;
  };

  QR.rows = function (qr) { return qr.modules.map(function (r) { return r.join(''); }); };

  /** function-pattern mask (finders, timing, alignment, format/version) - the animation draws these first */
  QR.functionMask = function (version) { return functionPatterns(version)[1]; };

  function pathData(qr, quiet) {
    var d = '';
    qr.modules.forEach(function (row, y) {
      for (var x = 0; x < row.length;) {
        if (row[x] === 1) { var s = x; while (x < row.length && row[x] === 1) { x++; } d += 'M' + (s + quiet) + ' ' + (y + quiet) + 'h' + (x - s) + 'v1h-' + (x - s) + 'z'; } else { x++; }
      }
    });
    return d;
  }
  function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  /** crisp SVG string, identical to QrEncoder::toSvg */
  QR.toSvg = function (qr, scale, quiet, fg, bg, title) {
    scale = scale == null ? 4 : scale; quiet = quiet == null ? 4 : quiet; fg = fg || '#000'; bg = bg == null ? '#fff' : bg; title = title || '';
    var n = qr.size + 2 * quiet, px = n * Math.max(1, scale);
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + n + ' ' + n + '" width="' + px + '" height="' + px + '" shape-rendering="crispEdges" role="img"' +
      (title ? ' aria-label="' + esc(title) + '"' : '') + '>' + (title ? '<title>' + esc(title) + '</title>' : '') +
      (bg && bg !== 'none' ? '<rect width="' + n + '" height="' + n + '" fill="' + esc(bg) + '"/>' : '') +
      '<path fill="' + esc(fg) + '" d="' + pathData(qr, quiet) + '"/></svg>';
  };

  /**
   * Build-up order for the animation: [x, y, delayMs] per dark module. The finder/alignment/timing patterns land first,
   * then the data modules sweep in diagonally from the top-left corner. Pure (tested in node).
   */
  QR.schedule = function (qr, duration) {
    duration = duration == null ? 900 : duration;
    var fn = QR.functionMask(qr.version), size = qr.size, out = [], maxD = 2 * (size - 1) || 1;
    qr.modules.forEach(function (row, y) {
      row.forEach(function (c, x) {
        if (c !== 1) { return; }
        var t = fn[y][x] ? 0.25 * Math.max(x, y) / size : 0.2 + 0.8 * (x + y) / maxD;
        out.push([x, y, Math.round(t * duration)]);
      });
    });
    return out;
  };

  /** the QR as a DOM <svg> (no HTML parsing): one background rect and one path */
  QR.toDom = function (qr, scale, quiet, fg, bg, title) {
    scale = scale == null ? 4 : scale; quiet = quiet == null ? 4 : quiet; fg = fg || '#000'; bg = bg == null ? '#fff' : bg;
    var NS = 'http://www.w3.org/2000/svg', n = qr.size + 2 * quiet, px = n * Math.max(1, scale), svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + n + ' ' + n); svg.setAttribute('width', px); svg.setAttribute('height', px);
    svg.setAttribute('shape-rendering', 'crispEdges'); svg.setAttribute('role', 'img');
    if (title) { svg.setAttribute('aria-label', title); }
    if (bg && bg !== 'none') {
      var r = document.createElementNS(NS, 'rect'); r.setAttribute('width', n); r.setAttribute('height', n); r.setAttribute('fill', bg); svg.appendChild(r);
    }
    var p = document.createElementNS(NS, 'path'); p.setAttribute('fill', fg); p.setAttribute('d', pathData(qr, quiet)); svg.appendChild(p);
    return svg;
  };

  /**
   * Render into a DOM element. opts: {scale, quiet, fg, bg, title, animate (default true), duration}.
   * With animation every dark module pops in along the sweep, then the per-module rects are swapped for the single crisp path.
   * Honours prefers-reduced-motion. Returns a Promise resolved with the final <svg>.
   */
  QR.render = function (el, qr, opts) {
    opts = opts || {};
    var quiet = opts.quiet == null ? 4 : opts.quiet;
    var svg = QR.toDom(qr, opts.scale || 4, quiet, opts.fg, opts.bg, opts.title);
    var reduce = typeof window !== 'undefined' && window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    while (el.firstChild) { el.removeChild(el.firstChild); }
    el.appendChild(svg);
    if (opts.animate === false || reduce) { return Promise.resolve(svg); }
    var NS = 'http://www.w3.org/2000/svg', duration = opts.duration || 900;
    var path = svg.querySelector('path'), g = document.createElementNS(NS, 'g');
    g.setAttribute('fill', opts.fg || '#000');
    path.style.opacity = '0';
    QR.schedule(qr, duration).forEach(function (s) {
      var r = document.createElementNS(NS, 'rect');
      r.setAttribute('x', s[0] + quiet); r.setAttribute('y', s[1] + quiet); r.setAttribute('width', 1); r.setAttribute('height', 1);
      r.style.transformBox = 'fill-box'; r.style.transformOrigin = 'center'; r.style.opacity = '0';
      if (r.animate) {
        r.animate([{ opacity: 0, transform: 'scale(0.2)' }, { opacity: 1, transform: 'scale(1.15)', offset: 0.7 }, { opacity: 1, transform: 'scale(1)' }],
          { duration: 260, delay: s[2], easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'forwards' });
      } else {
        r.style.opacity = '1';
      }
      g.appendChild(r);
    });
    svg.appendChild(g);
    return new Promise(function (resolve) {
      setTimeout(function () {
        path.style.opacity = '';
        if (g.parentNode) { g.parentNode.removeChild(g); }
        resolve(svg);
      }, duration + 300);
    });
  };

  if (typeof module !== 'undefined' && module.exports) { module.exports = QR; } else { root.HCQR = QR; }
})(typeof window !== 'undefined' ? window : globalThis);
