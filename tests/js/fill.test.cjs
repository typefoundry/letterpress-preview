// The substitutions the preview fills itself: composer test-js (node --test tests/js/*.test.cjs)
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { fillSimple, fillMailchimp, handlebarsHelpers } = require('../../templates/_fill.js');
const Handlebars = require('../../assets/handlebars.min.js');

test('simple: a value, a default, a substitution as the default', () => {
    assert.equal(fillSimple('{{Name}}, {{Bonus|0}}', { Name: 'Ann' }), 'Ann, 0');
    assert.equal(fillSimple('{{Name|{{Fallback}}}}', { Fallback: 'customer' }), 'customer');
    assert.equal(fillSimple('{{Name|x}}', { Name: '' }), 'x');
});

test('mailchimp: the merge tags in any case, the system ones given', () => {
    assert.equal(fillMailchimp('*|FNAME|* *|lname|* *|UNSUB|*', { fname: 'Ann', LNAME: 'Lee', UNSUB: 'https://u.test/' }), 'Ann Lee https://u.test/');
    assert.equal(fillMailchimp('[*|MISSING|*]', {}), '[]');
});

test('mailchimp: IF, IFNOT, ELSEIF, ELSE, nested blocks', () => {
    const tier = '*|IF:POINTS>=1000|*gold*|ELSEIF:POINTS>=100|*silver*|ELSE:|*none*|END:IF|*';
    assert.equal(fillMailchimp(tier, { POINTS: '1240' }), 'gold');
    assert.equal(fillMailchimp(tier, { POINTS: 150 }), 'silver');
    assert.equal(fillMailchimp(tier, { POINTS: 5 }), 'none');
    assert.equal(fillMailchimp('*|IF:VIP=yes|*V*|END:IF|*|*|IFNOT:VIP|*-*|END:IF|*', { VIP: 'yes' }), 'V|');
    assert.equal(fillMailchimp('*|IF:VIP|*', {}) + 'x', 'x');
    // The ELSE of an inner block of a false outer one stays hidden
    assert.equal(fillMailchimp('*|IF:A|**|IF:B|*b*|ELSE:|*c*|END:IF|**|END:IF|*.', { B: '' }), '.');
    assert.equal(fillMailchimp('*|IF:CITY="New York"|*NY*|END:IF|*', { CITY: 'New York' }), 'NY');
});

test('handlebars: the helpers of the mail services', () => {
    const engine = Handlebars.create();
    engine.registerHelper(handlebarsHelpers());
    const render = (source, data) => engine.compile(source)(data);

    assert.equal(render('{{#equals tier "gold"}}G{{else}}-{{/equals}}', { tier: 'gold' }), 'G');
    assert.equal(render('{{#equal tier "gold"}}G{{else}}-{{/equal}}', { tier: 'silver' }), '-');
    assert.equal(render('{{#greaterThan total 1000}}free{{else}}paid{{/greaterThan}}', { total: '1500' }), 'free');
    assert.equal(render('{{#and a b}}y{{else}}n{{/and}}{{#or a b}}y{{else}}n{{/or}}', { a: 1, b: 0 }), 'ny');
    assert.equal(render('{{length items}}', { items: [1, 2, 3] }), '3');
    assert.equal(render('{{insert name "default=customer"}}, {{insert city "default=Moscow"}}', { name: 'Ann' }), 'Ann, Moscow');
});
