// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Page } from '@playwright/test';

interface ContrastFailure {
  selector: string;
  fg: string;
  bg: string;
  ratio: number;
  minRatio: number;
}

export async function measureContrast(
  page: Page,
  checks: Array<{ selector: string; minRatio: number }>,
): Promise<ContrastFailure[]> {
  return page.evaluate((items) => {
    const parseColor = (raw: string): [number, number, number, number] => {
      const m = raw.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
      if (!m) return [0, 0, 0, 0];
      return [Number(m[1]), Number(m[2]), Number(m[3]), m[4] === undefined ? 1 : Number(m[4])];
    };
    const composite = (
      fg: [number, number, number, number],
      bg: [number, number, number, number],
    ): [number, number, number, number] => {
      const a = fg[3];
      if (a >= 0.999) return fg;
      const outA = a + bg[3] * (1 - a);
      if (outA <= 0) return [0, 0, 0, 0];
      return [
        Math.round((fg[0] * a + bg[0] * bg[3] * (1 - a)) / outA),
        Math.round((fg[1] * a + bg[1] * bg[3] * (1 - a)) / outA),
        Math.round((fg[2] * a + bg[2] * bg[3] * (1 - a)) / outA),
        outA,
      ];
    };
    const luminance = ([r, g, b]: [number, number, number, number]): number => {
      const channel = (c: number) => {
        const v = c / 255;
        return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
      };
      return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
    };
    const resolveBg = (el: Element): [number, number, number, number] => {
      const layers: Array<[number, number, number, number]> = [];
      let cur: Element | null = el;
      while (cur) {
        layers.push(parseColor(getComputedStyle(cur).backgroundColor));
        cur = cur.parentElement;
      }
      layers.push([255, 255, 255, 1]);
      return layers.reduceRight((acc, layer) => composite(layer, acc), [255, 255, 255, 1]);
    };

    const failures: ContrastFailure[] = [];
    for (const item of items) {
      const el = document.querySelector(item.selector);
      if (!el) continue;
      const style = getComputedStyle(el);
      if (style.display === 'none' || style.visibility === 'hidden') continue;
      const bg = resolveBg(el);
      const fg = composite(parseColor(style.color), bg);
      const l1 = luminance(fg);
      const l2 = luminance(bg);
      const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
      if (ratio < item.minRatio) {
        failures.push({
          selector: item.selector,
          fg: `rgb(${fg[0]}, ${fg[1]}, ${fg[2]})`,
          bg: `rgb(${bg[0]}, ${bg[1]}, ${bg[2]})`,
          ratio: Number(ratio.toFixed(2)),
          minRatio: item.minRatio,
        });
      }
    }
    return failures;
  }, checks);
}
