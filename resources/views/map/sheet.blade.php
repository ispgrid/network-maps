    // The details window can be made wider on a computer. The width is remembered in this browser.
    const grip = root.querySelector('#nm-grip'), frame = root.querySelector('.nm-frame'), SHEET_KEY = 'network-maps.sheet-width';
    const SHEET = {usual: 400, least: 300, room: 470};
    let sheetWidth = SHEET.usual;
    try { sheetWidth = Number(localStorage.getItem(SHEET_KEY)) || SHEET.usual; } catch (error) {}

    /** Shows the chosen width, but always leaves room for the tools and some map beside it. */
    function fitSheet() {
        const most = Math.max(SHEET.least, frame.clientWidth - SHEET.room), width = Math.round(Math.min(most, Math.max(SHEET.least, sheetWidth)));
        frame.style.setProperty('--nm-sheet', `${width}px`);
        frame.classList.toggle('nm-tight', frame.clientWidth - width < SHEET.room);
        for (const [name, value] of [['valuemin', SHEET.least], ['valuemax', most], ['valuenow', width]]) grip.setAttribute(`aria-${name}`, value);
        return width;
    }
    function setSheet(width) {
        sheetWidth = width;
        sheetWidth = fitSheet();
        try { localStorage.setItem(SHEET_KEY, sheetWidth); } catch (error) {}
    }
    grip.addEventListener('pointerdown', event => {
        event.preventDefault();
        const from = event.clientX, before = panel.offsetWidth, move = next => setSheet(before + from - next.clientX);
        const stop = () => { grip.classList.remove('moving'); grip.removeEventListener('pointermove', move); };
        grip.setPointerCapture(event.pointerId);
        grip.classList.add('moving');
        grip.addEventListener('pointermove', move);
        grip.addEventListener('lostpointercapture', stop, {once: true});
    });
    grip.addEventListener('dblclick', () => setSheet(SHEET.usual));
    grip.addEventListener('keydown', event => {
        const step = {ArrowLeft: 40, ArrowRight: -40}[event.key];
        if (step) { event.preventDefault(); setSheet(panel.offsetWidth + step); }
    });
    new ResizeObserver(() => { grip.style.height = `${panel.offsetHeight}px`; }).observe(panel);
    new ResizeObserver(fitSheet).observe(frame);
    fitSheet();
