define([], function () {
    'use strict';

    const same = (left, right) => String(left) === String(right);
    const valid = path => /^(?:0|[1-9]\d*)(?:\.[0-3]\.(?:0|[1-9]\d*)){0,3}$/.test(String(path));
    const segments = path => valid(path) ? String(path).split('.').map(Number) : [];
    const location = (parent, column, at) => ({parent, column, at});

    function list(blocks, parent, column) {
        return parent == null ? blocks : get(blocks, parent)?.columns?.[column]?.blocks;
    }

    function get(blocks, path) {
        const parts = segments(path);
        let block = blocks[parts.shift()];
        while (block && parts.length) block = block.columns?.[parts.shift()]?.blocks[parts.shift()];
        return block;
    }

    function paths(blocks, prefix = '') {
        return blocks.flatMap((block, index) => {
            const path = prefix + index;
            return [path, ...(block.columns || []).flatMap((column, i) => paths(column.blocks, path + '.' + i + '.'))];
        });
    }

    function place(path, after = false) {
        const parts = segments(path);
        if (!parts.length) return null;
        const at = parts.pop() + Number(after);
        const column = parts.pop() ?? null;
        return location(parts.length ? parts.join('.') : null, column, at);
    }

    function columnHeight(block) {
        if (!block.columns) return 0;
        return 1 + Math.max(0, ...block.columns.flatMap(column => column.blocks.map(columnHeight)));
    }

    function target(blocks, where, block) {
        if (!where || !block) return null;
        const siblings = list(blocks, where.parent, where.column);
        const depth = where.parent == null ? 0 : (segments(where.parent).length + 1) / 2;
        if (!siblings || !Number.isInteger(where.at) || where.at < 0 || where.at > siblings.length ||
            depth + columnHeight(block) > 3 || (where.parent != null && block.type === 'native')) return null;
        return siblings;
    }

    function canInsert(blocks, block, where) {
        return !!target(blocks, where, block) && paths(blocks).length + paths([block]).length <= 60 &&
            (block.type !== 'native' || !blocks.some(item => item.type === 'native'));
    }

    function insert(blocks, block, where) {
        if (!canInsert(blocks, block, where)) return null;
        list(blocks, where.parent, where.column).splice(where.at, 0, block);
        return paths(blocks).find(path => get(blocks, path) === block) ?? null;
    }

    function canMove(blocks, from, where) {
        const block = get(blocks, from), origin = place(from);
        const siblings = target(blocks, where, block);
        if (!origin || !siblings) return false;
        if (where.parent != null && (same(from, where.parent) || String(where.parent).startsWith(from + '.'))) return false;
        const previous = list(blocks, origin.parent, origin.column);
        if (previous !== siblings && previous === blocks && blocks.length === 1) return false;
        return siblings !== previous || ![origin.at, origin.at + 1].includes(where.at);
    }

    function move(blocks, from, where) {
        if (!canMove(blocks, from, where)) return null;
        const origin = place(from);
        const prev = list(blocks, origin.parent, origin.column);
        const next = list(blocks, where.parent, where.column);
        const at = where.at - Number(prev === next && where.at > origin.at);
        next.splice(at, 0, prev.splice(origin.at, 1)[0]);
        return paths(blocks).find(path => get(blocks, path) === next[at]) ?? null;
    }

    function remove(blocks, path) {
        const origin = place(path);
        if (!origin || !get(blocks, path)) return null;
        const siblings = list(blocks, origin.parent, origin.column);
        if (siblings === blocks && siblings.length === 1) return null;
        siblings.splice(origin.at, 1);
        if (!siblings.length) return String(origin.parent);
        const at = Math.min(origin.at, siblings.length - 1);
        return origin.parent == null ? String(at) : [origin.parent, origin.column, at].join('.');
    }

    function width(block, index, input) {
        const columns = block?.columns;
        if (!columns?.[index] || !Number.isFinite(input)) return false;
        const min = 15;
        const value = Math.max(min, Math.min(100 - (columns.length - 1) * min, Math.round(input)));
        if (columns[index].width === value) return false;
        const others = columns.filter((column, i) => i !== index);
        const target = 100 - value - min * others.length;
        const total = others.reduce((sum, column) => sum + column.width - min, 0);
        let available = target;
        others.forEach((column, i) => {
            const space = Math.min(available, Math.round(target * (total ? (column.width - min) / total : 1 / others.length)));
            column.width = min + (i === others.length - 1 ? available : space);
            available -= space;
        });
        columns[index].width = value;
        return true;
    }

    function upgrade(block) {
        if (block?.type !== 'columns' || block.columns) return false;
        block.columns = ['text', 'secondary'].map(field => {
            const child = {type: 'text', text: block[field], size: block.size, align: block.align, padding: 0};
            if (block.rich?.[field] != null) child.rich = {text: block.rich[field]};
            if (block.color) child.color = block.color;
            if (block.background) child.background = block.background;
            return {width: 50, blocks: [child]};
        });
        block.text = block.secondary = '';
        delete block.rich;
        return true;
    }

    return {get, list, paths, same, place, canInsert, insert, canMove, move, remove, width, upgrade};
});
