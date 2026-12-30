import {assertEqual, assertTrue} from './assert.js';
import {createRecentUploadsSection, renderRecentUploads} from '../../public/js/views/recentUploads.js';

export function testRecentUploadsSectionStartsInLoadingState() {
    const section = createRecentUploadsSection();
    assertEqual(section.element.tagName, 'SECTION');
    assertTrue(section.element.classList.contains('profile-recent-uploads'));
    assertEqual(section.element.querySelector('h2')?.textContent, 'Recent Uploads');
    assertTrue(section.grid.classList.contains('profile-recent-uploads-grid'));
    assertEqual(section.grid.getAttribute('aria-live'), 'polite');
    assertEqual(
        section.grid.querySelector('.profile-recent-uploads-status')?.textContent,
        'Loading recent uploads…',
    );
    assertEqual(section.grid.querySelectorAll('a').length, 0);
}

export function testRenderRecentUploadsLimitsFiltersAndMarksPendingTiles() {
    const section = createRecentUploadsSection();
    const uploads = Array.from({length: 18}, (_, index) => ({
        id: 100 + index,
        status: index === 4 ? 'pending_review' : 'accepted',
        thumbSrc: `/public/img/thumb/ab/${100 + index}.avif`,
    }));
    uploads.push(
        {id: 0, status: 'accepted', thumbSrc: '/public/img/thumb/ab/zero.avif'},
        {id: -1, status: 'accepted', thumbSrc: '/public/img/thumb/ab/negative.avif'},
        {id: '7', status: 'accepted', thumbSrc: '/public/img/thumb/ab/string.avif'},
        {id: 200, status: 'accepted', thumbSrc: ''},
        {id: 201, status: 'accepted'},
    );

    renderRecentUploads(section.grid, uploads);

    const tiles = [...section.grid.querySelectorAll('a')];
    assertEqual(tiles.length, 15, 'recent uploads should render at most fifteen valid tiles');
    assertEqual(tiles[0]?.getAttribute('href'), '/image?id=100');
    assertEqual(tiles[14]?.getAttribute('href'), '/image?id=114');
    assertEqual(tiles[0]?.getAttribute('data-image-id'), '100');
    assertEqual(tiles[0]?.getAttribute('aria-label'), 'View image 100');
    assertEqual(tiles[0]?.querySelector('img')?.getAttribute('src'), '/public/img/thumb/ab/100.avif');
    assertEqual(tiles[0]?.querySelector('img')?.getAttribute('alt'), '');
    assertTrue(tiles[4]?.classList.contains('tile-unapproved'), 'pending-review uploads keep the orange border class');
    assertTrue(!tiles[0]?.classList.contains('tile-unapproved'), 'accepted uploads keep the normal tile style');
    assertEqual(section.grid.querySelector('.profile-recent-uploads-status'), null);
}

export function testRenderRecentUploadsShowsEmptyStateForMissingOrInvalidData() {
    for (const value of [[], null, 'invalid', [{id: 0, thumbSrc: '/img.avif'}]]) {
        const section = createRecentUploadsSection();
        renderRecentUploads(section.grid, value);
        assertEqual(section.grid.querySelectorAll('a').length, 0);
        assertEqual(
            section.grid.querySelector('.profile-recent-uploads-status')?.textContent,
            'No uploads yet.',
        );
    }
}
