import Swiper from 'swiper';
import {A11y, Keyboard, Navigation, Pagination, Zoom} from 'swiper/modules';
import 'swiper/css';
import 'swiper/css/zoom';
import 'swiper/css/a11y';

const dialog = document.getElementById('portfolio-lightbox');
const wrapper = dialog.querySelector('.swiper-wrapper');
const count = dialog.querySelector('.lb-count');
const previous = dialog.querySelector('.lb-prev');
const next = dialog.querySelector('.lb-next');
let gallery;
let opener;

function slideFor(link) {
    const slide = document.createElement('figure');
    slide.className = 'swiper-slide';
    const zoom = document.createElement('div');
    zoom.className = 'swiper-zoom-container';
    const image = document.createElement('img');
    image.src = link.href;
    image.alt = link.querySelector('img')?.alt || '';
    image.loading = 'lazy';
    const caption = document.createElement('figcaption');
    caption.textContent = link.dataset.caption || '';
    zoom.append(image);
    slide.append(zoom, caption);
    return slide;
}

function openGallery(link) {
    const items = [...document.querySelectorAll('a[data-lightbox]')]
        .filter(item => item.dataset.lightbox === link.dataset.lightbox);
    opener = link;
    wrapper.replaceChildren(...items.map(slideFor));
    count.hidden = previous.hidden = next.hidden = items.length < 2;
    dialog.showModal();
    gallery = new Swiper(dialog.querySelector('.swiper'), {
        modules: [A11y, Keyboard, Navigation, Pagination, Zoom],
        initialSlide: items.indexOf(link),
        rewind: true,
        keyboard: {enabled: true, pageUpDown: false},
        navigation: {nextEl: next, prevEl: previous},
        a11y: {prevSlideMessage: 'الصورة السابقة', nextSlideMessage: 'الصورة التالية',
            slideLabelMessage: '{{index}} من {{slidesLength}}'},
        zoom: true,
        pagination: {
            el: count,
            type: 'fraction',
            renderFraction: (current, total) => `<span class="${current}"></span> من <span class="${total}"></span>`,
        },
    });
}

dialog.addEventListener('close', () => {
    gallery?.destroy(true, true);
    gallery = undefined;
    wrapper.replaceChildren();
    opener?.focus();
});
dialog.addEventListener('click', event => {
    if (event.target === dialog || event.target.closest('.lb-close')) dialog.close();
});

    // Older publications predate stored video dimensions.
    function usePosterSize(box, poster) {
        if (!box.style.aspectRatio && poster.naturalWidth && poster.naturalHeight) {
            box.style.aspectRatio = poster.naturalWidth + ' / ' + poster.naturalHeight;
        }
    }
    document.querySelectorAll('.video img').forEach(function (poster) {
        var box = poster.closest('.video');
        if (poster.complete) usePosterSize(box, poster);
        else poster.addEventListener('load', function () { usePosterSize(box, poster); }, {once: true});
    });

document.addEventListener('click', event => {
    const link = event.target.closest('a[data-lightbox]');
    if (link && typeof dialog.showModal === 'function') {
        event.preventDefault();
        openGallery(link);
        return;
    }
        var play = event.target.closest && event.target.closest('[data-video-src] > a.video-play');
        if (play) {
            event.preventDefault();
            var box = play.parentElement;
            var frame = document.createElement('iframe');
            frame.src = box.getAttribute('data-video-src');
            frame.title = box.getAttribute('data-video-title') || '';
            frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
            frame.allowFullscreen = true;
            frame.referrerPolicy = 'no-referrer';
            box.replaceChild(frame, play);
            frame.focus();
        }
    });

