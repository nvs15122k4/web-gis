import { initFirstHint } from './first-hint';
import { initMap } from './map';
import { initRipple } from './motion';
import { loadDataStatus } from './status';
import { initTabTips } from './tab-tips';
import { mountIslands } from './react/mount';

document.addEventListener('DOMContentLoaded', () => {
    initRipple();
    if (document.getElementById('map')) {
        initMap();
        mountIslands();
        initFirstHint(document, () => initTabTips());
        loadDataStatus();
    }
});
