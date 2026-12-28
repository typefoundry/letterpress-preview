// The example of the first screen: the width and the colors of the email, and each line of the code tied to its part of the email
{
    const root = document.documentElement;
    const screen = document.querySelector('.screen'), mail = screen.querySelector('iframe');
    const sizes = [...document.querySelectorAll('[data-width]')], schemes = [...document.querySelectorAll('[data-scheme]')];
    const marks = screen.querySelector('.marks'), hint = document.querySelector('.hint'), advice = hint.textContent;
    let width = screen.clientWidth < 480 ? 375 : 640, scheme = root.dataset.ui;

    const fit = () => {
        const scale = Math.min(1, screen.clientWidth / width);
        mail.style.cssText = `width:${width}px;height:${screen.clientHeight / scale}px;margin-left:${Math.max(0, (screen.clientWidth - width * scale) / 2)}px;transform:scale(${scale})`;
        place();
        sizes.forEach((button) => button.setAttribute('aria-pressed', String(width === Number(button.dataset.width))));
    };
    // The dark mode of the email itself: its own @media (prefers-color-scheme: dark), turned on or off
    const tone = () => {
        const page = mail.contentDocument;
        schemes.forEach((button) => button.setAttribute('aria-pressed', String(scheme === button.dataset.scheme)));
        for (const sheet of page?.styleSheets ?? []) {
            for (const rule of sheet.cssRules) {
                if (!rule.media) continue;
                rule.query ??= rule.media.mediaText;
                if (/prefers-color-scheme:\s*dark/.test(rule.query)) rule.media.mediaText = 'dark' === scheme ? 'all' : 'not all';
            }
        }
        const paper = page?.querySelector('.page');
        if (paper) screen.style.background = mail.style.background = page.defaultView.getComputedStyle(paper).backgroundColor;
    };

    // The tags of the template, from the build: {type, class, parent, loop}. Their elements are found in the same order
    const nodes = JSON.parse(screen.dataset.nodes);
    const selectors = { Html: 'body', Head: 'body', Body: '.page', Container: '.lp-container', Row: '.lp-grid, .lp-row', Column: '.lp-column', Text: '.lp-text', Heading: '.lp-heading', Img: '.lp-img', Button: '.lp-button-cell' };
    const owner = new Map(); // element of the email => number of its tag
    const find = () => {
        owner.clear();
        // Each tag, then what is inside of it: a tag of your own has its template after the email
        const visit = (id) => {
            const node = nodes[id];
            // A tag of your own is what its template begins with
            const first = nodes.find((inner) => inner.parent === id);
            const own = !selectors[node.type] && !node.class && first;
            const page = mail.contentDocument, selector = own ? selectors[first.type] ?? '.' + first.class : selectors[node.type] ?? (node.class ? '.' + node.class : 'nothing');
            const free = (place) => [...(place.matches(selector) ? [place] : []), ...place.querySelectorAll(selector)].filter((element) => !owner.has(element));
            if (['Html', 'Head', 'Body', 'Container'].includes(node.type)) node.elements = [page.querySelector(selector)];
            else node.elements = nodes[node.parent].elements.flatMap((place) => node.loop ? free(place) : free(place).slice(0, 1));
            node.elements.forEach((element) => { if ('Head' !== node.type && !own) owner.set(element, id); });
            nodes.forEach((inner, next) => { if (inner.parent === id) visit(next); });
        };
        visit(0);
    };
    const inside = (id, parent) => { for (; null !== id; id = nodes[id].parent) if (id === parent) return true; return false; };
    // ".bids .Column" is a Column in the part with the class "bids"
    const named = (id, name) => nodes[id].class === name || nodes[id].type === name;
    const styled = (selector) => nodes.map((_, id) => id).filter((id) => selector.split(',').some((one) => {
        const names = one.trim().split(/\s+/).map((name) => name.slice(1));
        if (!named(id, names.pop())) return false;
        let up = nodes[id].parent;
        while (names.length && null !== up) { if (named(up, names.at(-1))) names.pop(); up = nodes[up].parent; }
        return !names.length;
    }));

    // A calm scroll of the box, never of the page: slower at both ends; the wheel takes over. As in the preview
    const glides = new Map();
    const stopGlide = (box) => { cancelAnimationFrame(glides.get(box)); glides.delete(box); };
    const glide = (box, to) => {
        stopGlide(box);
        const from = box.scrollTop, way = Math.max(0, Math.min(to, box.scrollHeight - box.clientHeight)) - from;
        if (Math.abs(way) < 2) return;
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) { box.scrollTop = from + way; return; }
        const time = Math.min(900, 380 + Math.abs(way) * .3);
        let start = null;
        const step = (now) => {
            const part = Math.min(1, (now - (start ??= now)) / time);
            box.scrollTop = from + way * (part < .5 ? 4 * part ** 3 : 1 - (2 - 2 * part) ** 3 / 2);
            part < 1 ? glides.set(box, requestAnimationFrame(step)) : glides.delete(box);
        };
        glides.set(box, requestAnimationFrame(step));
    };
    // Only when nothing of the target is on the screen, and then to the upper third
    const bring = (box, view, targets) => {
        if (!targets.length || targets.some(({ top, bottom }) => Math.min(bottom, view.bottom) - Math.max(top, view.top) >= Math.min(bottom - top, 60) - 1)) { stopGlide(box); return; }
        glide(box, box.scrollTop + targets[0].top - view.top - (view.bottom - view.top) * .3);
    };
    // The pointer passes over many things on its way: the scroll waits until it stays, the marks do not blink in between
    let scrolling = 0, leaving = 0, marked = [], label = '';
    const wait = (move) => { clearTimeout(scrolling); scrolling = setTimeout(move, 220); };

    const listings = [...document.querySelectorAll('.listing')];
    const lines = [...document.querySelectorAll('.line[data-node]')], rules = [...document.querySelectorAll('.line[data-css]')];
    // The lines of PHP: about a part of the email, or all of it
    const about = [...document.querySelectorAll('.line[data-about]')];
    // The marks lie over the frame, which is scaled
    const draw = () => {
        const scale = Math.min(1, screen.clientWidth / width), left = parseFloat(mail.style.marginLeft) || 0;
        const boxes = marked.map((element) => element.getBoundingClientRect()).filter((box) => box.width && box.height);
        while (marks.childElementCount > boxes.length) marks.lastElementChild.remove();
        boxes.forEach((box, index) => {
            // The same marks move to the next elements
            const mark = marks.children[index] ?? marks.appendChild(document.createElement('div'));
            mark.style.cssText = `left:${left + box.left * scale}px;top:${box.top * scale}px;width:${box.width * scale}px;height:${box.height * scale}px`;
            // A tint over the whole email would change its colors
            mark.className = box.height * scale > 400 ? 'large' : '';
            if (index) return;
            const name = mark.firstElementChild ?? mark.appendChild(document.createElement('span'));
            name.textContent = label;
            name.className = box.top * scale < 24 ? 'inside' : '';
        });
        return boxes.length;
    };
    // The email has moved under the marks: at once, without the way
    function place() {
        if (!marked.length) return;
        marks.classList.add('still');
        draw();
        marks.offsetWidth;
        marks.classList.remove('still');
    }
    const unline = () => [...lines, ...rules, ...about].forEach((line) => line.classList.remove('on', 'in'));
    const show = (ids, from, elements = ids.flatMap((id) => nodes[id].elements)) => {
        clearTimeout(leaving);
        unline();
        for (const id of ids) {
            for (const listing of listings) {
                const own = lines.filter((line) => Number(line.dataset.node) === id && listing.contains(line)), last = own.at(-1);
                // <Html> and <Body> are the whole code: only where they begin and end
                const whole = ['Html', 'Body'].includes(nodes[id].type);
                for (let line = own[0]; line; line = line === last ? null : line.nextElementSibling) {
                    if (line === own[0] || line === last) line.classList.add('on');
                    else if (!whole) line.classList.add('in');
                }
            }
        }
        // A tag lights its CSS too
        rules.filter((line) => from?.dataset?.css ? line.dataset.rule === from.dataset.rule : styled(line.dataset.css).some((id) => ids.includes(id))).forEach((line) => line.classList.add('on'));
        marked = elements;
        label = from?.dataset?.css ?? from?.dataset?.label ?? (ids.length ? `<${nodes[ids[0]].type}>` : '');
        marks.classList.remove('out');
        const count = draw();
        hint.textContent = count > 1 ? `${label} ${count} times in the email` : advice;
        if ('mail' === from) wait(() => {
            const lit = [...document.querySelectorAll('.forme pre:not([hidden]) .line.on')].map((line) => line.getBoundingClientRect());
            const box = document.querySelector('.forme pre:not([hidden])');
            bring(box, box.getBoundingClientRect(), lit);
        });
        else if (from) wait(() => {
            const view = mail.contentWindow;
            bring(mail.contentDocument.scrollingElement, { top: 0, bottom: view.innerHeight }, elements.map((element) => element.getBoundingClientRect()).filter((box) => box.height));
        });
    };
    const forget = () => {
        clearTimeout(scrolling); clearTimeout(leaving);
        leaving = setTimeout(() => { marks.classList.add('out'); unline(); hint.textContent = advice; }, 160);
    };

    // The code appears line by line, and the email with it. Once, where the page asks for it: data-play
    let timer = 0, played = false, stop = () => {};
    const play = () => {
        stop();
        clearTimeout(scrolling);
        document.querySelector('.forme [role=tab]').click();
        const code = [...document.querySelectorAll('#p-code .line:not([data-sheet])')], box = code[0].parentElement;
        const parts = nodes.map((node) => ['Html', 'Head', 'Body', 'Container'].includes(node.type) ? [] : node.elements);
        show([]);
        code[0].parentElement.scrollTop = mail.contentDocument.scrollingElement.scrollTop = 0;
        code.forEach((line) => { line.style.opacity = 0; });
        parts.flat().forEach((element) => { element.style.opacity = 0; element.style.transition = 'opacity .3s'; });
        const put = (line) => { line.style.opacity = ''; (parts[line.dataset.node] ?? []).forEach((element) => { element.style.opacity = ''; }); };
        let next = 0;
        root.dataset.built = 0;
        const end = () => show([nodes.findIndex((node) => [node.class, node.type].includes(screen.dataset.shown))]);
        stop = () => { clearInterval(timer); code.slice(next).forEach(put); next = code.length; stop = () => {}; root.dataset.built = 3; };
        timer = setInterval(() => {
            code.forEach((line) => line.classList.toggle('on', line === code[next]));
            box.scrollTop = Math.max(0, code[next].offsetTop - box.offsetTop - box.clientHeight + 60);
            put(code[next++]);
            root.dataset.built = Math.floor(3 * next / code.length);
            if (next >= code.length) { stop(); end(); glide(box, 0); }
        }, 70);
    };

    const ready = () => {
        const page = mail.contentDocument;
        if (!page || 'loading' === page.readyState || !page.querySelector('.page')) return false; // its images may come later
        page.documentElement.style.scrollbarWidth = 'none';
        tone();
        find();
        show([nodes.findIndex((node) => [node.class, node.type].includes(screen.dataset.shown))]);
        if ('play' in screen.dataset && !played && !matchMedia('(prefers-reduced-motion: reduce)').matches) play();
        played = true;
        const point = (event) => {
            stop();
            for (let element = event.target; element; element = element.parentElement) {
                if (owner.has(element)) return show([owner.get(element)], 'mail', [element]);
            }
            forget();
        };
        page.documentElement.addEventListener('mouseleave', () => { if (nodes[0].elements) forget(); });
        page.addEventListener('scroll', place, { passive: true });
        page.addEventListener('wheel', () => stopGlide(page.scrollingElement), { passive: true });
        new ResizeObserver(place).observe(page.documentElement); // its images have come
        page.onmouseover = point;
        page.onclick = (event) => { event.preventDefault(); point(event); }; // the links of the example lead nowhere
        return true;
    };
    const known = (action) => () => { if (nodes[0].elements) { stop(); action(); } };
    lines.forEach((line) => {
        line.onmouseenter = line.onclick = known(() => {
            const id = Number(line.dataset.node);
            'Head' === nodes[id].type ? forget() : show([id], line); // the head is nowhere in the email
        });
    });
    about.forEach((line) => {
        line.onmouseenter = line.onclick = known(() => { show(line.dataset.about.split(' ').map(Number), line); line.classList.add('on'); });
    });
    rules.forEach((line) => { line.onmouseenter = line.onclick = known(() => { const ids = styled(line.dataset.css); ids.length ? show(ids, line) : forget(); }); });
    document.querySelectorAll('.forme pre').forEach((pre) => {
        pre.addEventListener('mouseleave', () => { if (nodes[0].elements) forget(); });
        pre.addEventListener('wheel', () => stopGlide(pre), { passive: true });
    });

    // The built HTML is of the code seen last. Not data-built: the animation sets it on the page
    listings.forEach((listing) => new MutationObserver(() => {
        if (!listing.hidden) document.querySelectorAll('#p-html > [data-of]').forEach((html) => { html.hidden = html.dataset.of !== listing.id; });
    }).observe(listing, { attributeFilter: ['hidden'] }));

    sizes.forEach((button) => { button.onclick = () => { width = Number(button.dataset.width); fit(); tone(); }; });
    schemes.forEach((button) => { button.onclick = () => { scheme = button.dataset.scheme; tone(); }; });
    document.querySelector('[data-ui-toggle]').addEventListener('click', () => { scheme = root.dataset.ui; tone(); }); // the email follows the page
    addEventListener('resize', () => { fit(); tone(); });
    fit();
    const loading = setInterval(() => { if (ready()) clearInterval(loading); }, 50);
}
