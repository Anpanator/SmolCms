/**
 * Recent uploads section shared by public profiles. Importing this module has
 * no side effects.
 */
import {el} from '../dom.js';
import {parsePositiveIdNumber} from '../ids.js';
import {RoutePath} from '../routes.js';

const RECENT_UPLOADS_LIMIT = 15;

export function createRecentUploadsSection() {
    const grid = el('div', {
        className: 'profile-recent-uploads-grid',
        attributes: {'aria-live': 'polite'},
        children: [createRecentUploadsStatus('Loading recent uploads…')],
    });
    return {
        element: el('section', {
            className: 'profile-recent-uploads',
            children: [
                el('h2', {className: 'profile-recent-uploads-title', children: 'Recent Uploads'}),
                grid,
            ],
        }),
        grid,
    };
}

export function renderRecentUploads(grid, recentUploads) {
    const uploads = Array.isArray(recentUploads)
        ? recentUploads.filter((image) => parsePositiveIdNumber(image?.id) !== null
            && typeof image.thumbSrc === 'string'
            && image.thumbSrc !== '').slice(0, RECENT_UPLOADS_LIMIT)
        : [];

    if (uploads.length === 0) {
        grid.replaceChildren(createRecentUploadsStatus('No uploads yet.'));
        return;
    }

    grid.replaceChildren(...uploads.map(createRecentUploadTile));
}

function createRecentUploadTile(image) {
    return el('a', {
        className: `tile tile--link${image.status === 'pending_review' ? ' tile-unapproved' : ''}`,
        attributes: {
            href: `${RoutePath.IMAGE_DISPLAY}?id=${encodeURIComponent(String(image.id))}`,
            'data-image-id': image.id,
            'aria-label': `View image ${image.id}`,
        },
        children: el('img', {
            className: 'tile-image',
            attributes: {src: image.thumbSrc, alt: '', loading: 'lazy'},
        }),
    });
}

function createRecentUploadsStatus(text) {
    return el('p', {className: 'profile-recent-uploads-status', children: text});
}
