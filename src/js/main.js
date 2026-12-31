import * as Ajax from './ajax.js';
import * as Artist from './artist.js';
import * as Base from './base.js';
import * as Lyrics from './lyrics.js';
import * as Multiselect from './multiselect.js';
import './preferences.js';
import './rowlist.js';
import * as Search from './search.js';
import * as Sidebar from './sidebar.js';
import * as Slideshow from './slideshow.js';
import * as Symbols from './symbols.js';
import * as Tools from './tools.js';

// without this, every jQuery UI dialog titles its close button "Close" whatever the user's language
$.ui.dialog.prototype.options.closeText = jsCloseTitle;

Object.assign(window, Ajax);
Object.assign(window, Base);
Object.assign(window, Lyrics);
Object.assign(window, Tools);
Object.assign(window, Search);
Object.assign(window, Sidebar);
Object.assign(window, Artist);
Object.assign(window, Slideshow);
Object.assign(window, Multiselect);
Object.assign(window, Symbols);