/*
 * The substitutions of "As received" the preview fills itself, as the mail services do: simple, Mailchimp, and the
 * common helpers for handlebars.js. window.LetterpressFill in the page, a module for the tests
 * (composer test-js).
 */
(function (root, factory) {
    if ('object' === typeof module && module.exports) module.exports = factory();
    else root.LetterpressFill = factory();
})('undefined' !== typeof self ? self : this, function () {
    'use strict';

    // Name, Name|default, Name|(another substitution) in double braces: the inner one first
    const fillSimple = (source, data) => {
        let previous;
        do {
            previous = source;
            source = source.replace(/\{\{(\w+)(?:\|((?:(?!\{\{|\}\}).)*))?\}\}/g, (match, name, fallback) => {
                const value = data[name];
                return null !== value && undefined !== value && '' !== value ? String(value) : (fallback ?? '');
            });
        } while (source !== previous);
        return source;
    };
    // Mailchimp: *|FNAME|* (the names in any case), *|IF:X|*, *|IF:X=v|* (=, !=, >, <, >=, <=), *|IFNOT:|*, *|ELSEIF:|*, *|ELSE:|*, *|END:IF|*
    const fillMailchimp = (source, data) => {
        const keys = new Map(Object.keys(data).map((key) => [key.toUpperCase(), key]));
        const get = (name) => keys.has(name.toUpperCase()) ? data[keys.get(name.toUpperCase())] : undefined;
        const test = (condition) => {
            const match = condition.match(/^\s*(\w+)\s*(!=|>=|<=|=|>|<)?\s*(.*?)\s*$/);
            if (!match) return false;
            const value = get(match[1]);
            if (!match[2]) return undefined !== value && null !== value && '' !== value && false !== value && 0 !== value;
            const a = String(value ?? ''), b = match[3].replace(/^(["'])(.*)\1$/, '$2');
            const numbers = '' !== a && '' !== b && !isNaN(a) && !isNaN(b);
            const [x, y] = numbers ? [Number(a), Number(b)] : [a, b];
            return { '=': x === y, '!=': x !== y, '>': x > y, '<': x < y, '>=': x >= y, '<=': x <= y }[match[2]];
        };
        const frames = [];
        let output = '';
        for (const part of source.split(/(\*\|[^|*\r\n]{1,200}\|\*)/)) {
            const tag = part.match(/^\*\|(.*)\|\*$/)?.[1].trim();
            const active = frames.every((frame) => frame.active);
            let match;
            if (undefined === tag) { if (active) output += part; }
            else if ((match = tag.match(/^(IF|IFNOT):(.*)$/))) { const on = active && ('IF' === match[1]) === test(match[2]); frames.push({ active: on, done: on || !active }); }
            else if ((match = tag.match(/^ELSEIF:(.*)$/)) && frames.length) { const frame = frames.at(-1); frame.active = !frame.done && test(match[1]); frame.done ||= frame.active; }
            else if ('ELSE:' === tag && frames.length) { const frame = frames.at(-1); frame.active = !frame.done; frame.done = true; }
            else if ('END:IF' === tag) frames.pop();
            else if (active) output += String(get(tag) ?? '');
        }
        return output;
    };
    // The helpers the mail services add to Handlebars (equals, equal, notEquals, greaterThan, lessThan, and, or, length, insert),
    // for Handlebars.registerHelper()
    const handlebarsHelpers = () => {
        const block = (test) => function (...args) { const options = args.pop(); return test(...args) ? options.fn(this) : options.inverse(this); };
        return {
            equals: block((a, b) => a == b), equal: block((a, b) => a == b), notEquals: block((a, b) => a != b),
            greaterThan: block((a, b) => Number(a) > Number(b)), lessThan: block((a, b) => Number(a) < Number(b)),
            and: block((...values) => values.every(Boolean)), or: block((...values) => values.some(Boolean)),
            length: (value) => value?.length ?? 0,
            insert: (value, fallback) => (null === value || undefined === value || '' === value) && 'string' === typeof fallback ? fallback.replace(/^default=/, '') : value,
        };
    };

    return { fillSimple, fillMailchimp, handlebarsHelpers };
});
