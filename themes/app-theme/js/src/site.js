import './minicollapse.js';

// i-max theme behaviours, ported from jQuery to dependency-free modules.
// Order matters: imax-nav adds the .colorbar spans before imax-sidemenu clones the nav.
import './imax-nav.js';
import './imax-sidemenu.js';
import './imax-sticky.js';
import './imax-misc.js';
import './imax-slider.js';
import './imax-masonry.js';

/**
 * Bootstrap Collapse is now active.
 * Use standard BS5 data attributes in markup - no further setup needed:
 *
 *   <button data-bs-toggle="collapse" data-bs-target="#myElement">Toggle</button>
 *   <div id="myElement" class="collapse">...</div>
 */
