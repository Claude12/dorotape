import smoothScroll from './lib/smooth-scroll';
import animations from './lib/animations';
import { initHeader } from './lib/header';
import { initTierTable } from './lib/tier-table';
import { initVariationPriceSwap } from './lib/variation-price';
import { initFilterBar } from './lib/filter-bar';
import { initCategorySort } from './lib/category-sort';
import { initCategoryFilters } from './lib/category-filters';
import { initShopFilters } from './lib/shop-filters';
import { initCutRows } from './lib/cut-size-rows';
import { initQuickAdd } from './lib/quick-add';
import { initQtyStep } from './lib/qty-step';
import { initTestimonials } from './lib/testimonial';
import { initToast } from './lib/toast';
import { initVideo } from './lib/video';
import { initAccordion } from './lib/accordion';
import { initScrollers } from './lib/scroller';
import { initCaseFilter } from './lib/case-filter';
import { initFreeDelivery } from './lib/free-delivery';
import { initRewardPoints } from './lib/reward-points';
import { initShareBasket } from './lib/share-basket';
import { initPostGallery } from './lib/post-gallery';
import { initHeroSlideshow } from './lib/hero-slideshow';
import { initBreadcrumbRoute } from './lib/breadcrumb-route';

/*
 * Each feature starts independently. Run bare, a throw in any one of these
 * takes down every later one, which is how a fault in the cut-to-size panel
 * could silently disable the quantity lock on the same page.
 */
const features = [
  smoothScroll,
  animations,
  initHeader,
  initTierTable,
  initVariationPriceSwap,
  initFilterBar,
  initCategorySort,
  initCategoryFilters,
  initShopFilters,
  initCutRows,
  initQuickAdd,
  initQtyStep,
  initTestimonials,
  // Before the toast: it sets the "Continue shopping" link the basket toast
  // reads as it is raised (Site Edits (1), Product Page row 30).
  initBreadcrumbRoute,
  initToast,
  initVideo,
  initAccordion,
  initScrollers,
  initCaseFilter,
  initFreeDelivery,
  initRewardPoints,
  initShareBasket,
  initPostGallery,
  initHeroSlideshow,
];

document.addEventListener('DOMContentLoaded', () => {
  features.forEach((init) => {
    try {
      init();
    } catch (e) {
      if (window.console && window.console.error) {
        window.console.error('dorotape: ' + init.name + ' failed', e);
      }
    }
  });
});
