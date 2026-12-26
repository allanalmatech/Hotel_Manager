'use strict';

if (document.querySelector('.paid')?.dataset.print) {
    addEventListener('load', () => document.fonts.ready.then(() => print()));
}
