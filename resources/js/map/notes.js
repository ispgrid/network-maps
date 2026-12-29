// Notes and photos of a place or a cable. "item" is {place} or {cable}, as the card has it.
const MOST_PIXELS = 1600;
const noteItem = item => item.place ? placeOf(item.place) : cableOf(item.cable);
const noteType = item => item.place ? ['place', Number(item.place)] : ['cable', Number(item.cable)];
const photosOf = item => { const [type, id] = noteType(item); return graph.photos.filter(photo => Number(photo[`${type}_id`]) === id); };
const photoSource = photo => `${settings.photos}/${Number(photo.id)}`;

/** The line on the card that says there is something to read or see. */
function noteLine(item) {
    const text = noteItem(item).notes, count = photosOf(item).length;
    return (text || count > 0) && el('button', {type: 'button', class: 'nm-note', 'data-key': 'note', click: () => notesDialog(item)}, icon('note'), el('span', {}, text && el('span', {class: 'text'}, text), count > 0 && el('small', {}, plural(count, 'photo'))));
}
const noteEntry = item => (canEdit || noteItem(item).notes || photosOf(item).length > 0) && ['note', 'Notes and photos', () => ui.page && ui.page === item.place ? showTab('notes') : notesDialog(item)];

function notesDialog(item) {
    dialog('Notes and photos', el('p', {class: 'nm-quiet'}, item.place ? noteItem(item).name : Sockets.cableName(graph, noteItem(item))), notesBox(item, closeDialog));
}

/** The text and the photos. "saved" runs after the note is saved. */
function notesBox(item, saved = null) {
    const [type, id] = noteType(item), alert = alertBox();
    let before = noteItem(item).notes ?? '';
    const shots = el('div', {class: 'nm-shots'}), news = el('div', {class: 'nm-list', 'aria-live': 'polite'});
    const text = el('textarea', {rows: 5, maxlength: 5000, 'aria-label': 'Note', placeholder: canEdit ? 'What should the next technician know?' : 'Nothing is written here.', readonly: !canEdit, input: () => { save.hidden = text.value.trim() === before; }});
    text.value = before;
    const save = button('Save note', async () => {
        const put = value => send('saveNote', type, id, value, Number(noteItem(item).revision)), old = before, value = text.value.trim();
        if (await change('Note saved', () => put(value), () => put(old), {alert})) {
            before = value;
            save.hidden = true;
            saved?.();
        } else if (noteItem(item) && (noteItem(item).notes ?? '') !== old) {
            before = noteItem(item).notes ?? '';
            alert.append(el('p', {}, before ? `The note now says: ${before}` : 'The note is empty now.'));
        }
    }, 'key wide', {hidden: true});
    const paint = () => shots.replaceChildren(...photosOf(item).map((photo, index) => el('button', {type: 'button', class: 'shot', 'aria-label': `Open photo ${index + 1}`, click: () => photoDialog(item, photo, saved ? () => notesDialog(item) : null)}, el('img', {src: photoSource(photo), alt: '', loading: 'lazy'}))), ...(canEdit ? [adder] : []));
    const input = el('input', {type: 'file', accept: 'image/*', multiple: true, change: () => { const files = [...input.files]; input.value = ''; addPhotos(item, files, news, paint); }});
    const adder = el('label', {class: 'add'}, icon('plus'), 'Add photo', input);
    paint();
    const box = el('div', {class: 'nm-notes'}, canEdit || before ? text : el('p', {class: 'nm-quiet'}, 'Nothing is written here.'), alert, save, shots, news);
    /** After fresh data: shows what is stored now, or says it when something else was typed. */
    box.follow = () => {
        const now = noteItem(item).notes ?? '', typed = text.value.trim();
        paint();
        if (now === before) return;
        if (typed === before) text.value = now;
        else if (typed !== now) { alert.textContent = `Someone changed this note. ${now ? `The note now says: ${now}` : 'The note is empty now.'}`; alert.hidden = false; }
        before = now;
        save.hidden = text.value.trim() === now;
    };
    return box;
}

/** Sends the photos one after another. One that is refused says why, and the others go on. */
async function addPhotos(item, files, news, paint) {
    const [type, id] = noteType(item);
    let added = 0;
    for (const [index, file] of files.entries()) {
        const line = el('div', {class: 'nm-quiet'}, `Photo ${index + 1} of ${files.length}: getting ready`), say = text => { line.textContent = `Photo ${index + 1} of ${files.length}: ${text}`; };
        news.append(line);
        try {
            const small = await shrink(file);
            await new Promise((done, fail) => $wire.upload('photo', small, done, () => fail(refusal('It could not be sent. Check your connection and try again.')), event => say(`${event.detail.progress}% sent`)));
            const photo = await send('addPhoto', type, id);
            if (!byId(graph.photos, photo.id)) graph.photos.push(photo);
            added++;
            line.remove();
            paint();
        } catch (error) {
            if (!error.refused) console.error(error);
            line.replaceWith(el('div', {class: 'nm-alert'}, `${file.name}: ${error.refused ? error.message : 'It was not saved. Check your connection and your permissions, then try again.'}`));
        }
    }
    if (!added || !root.isConnected) return;
    drawCard();
    toast(`${plural(added, 'photo')} added`);
}
const refusal = text => Object.assign(new Error(text), {refused: true});

/** A smaller JPEG saves data. The place where the photo was taken, hidden in the file, does not come along. */
async function shrink(file) {
    const image = await createImageBitmap(file, {imageOrientation: 'from-image'}).catch(() => null);
    if (!image) throw refusal('This file is not a photo that can be read. Use JPEG, PNG or WebP.');
    const scale = Math.min(1, MOST_PIXELS / Math.max(image.width, image.height)), canvas = el('canvas', {width: Math.max(1, Math.round(image.width * scale)), height: Math.max(1, Math.round(image.height * scale))}), pen = canvas.getContext('2d');
    // A see-through picture gets a white background instead of a black one.
    pen.fillStyle = '#fff';
    pen.fillRect(0, 0, canvas.width, canvas.height);
    pen.drawImage(image, 0, 0, canvas.width, canvas.height);
    image.close();
    const blob = await new Promise(done => canvas.toBlob(done, 'image/jpeg', .85));
    if (!blob) throw refusal('This photo could not be made smaller.');
    return new File([blob], 'photo.jpg', {type: 'image/jpeg'});
}

function photoDialog(item, photo, back) {
    const alert = alertBox(), leave = () => back ? back() : closeDialog(), remove = button([icon('bin'), 'Remove'], async () => {
        if (remove.dataset.sure === undefined) { remove.dataset.sure = ''; return remove.replaceChildren('Remove for good'); }
        if (await change('Photo removed', () => send('removePhoto', Number(photo.id)), null, {alert})) { ui.memo = null; drawPage(); leave(); }
    }, 'red');
    dialog(`Photo ${photosOf(item).indexOf(photo) + 1} of ${photosOf(item).length}`, el('img', {class: 'nm-photo', src: photoSource(photo), alt: ''}), alert, el('div', {class: 'nm-big'}, button('Back', leave), canEdit && remove));
}
