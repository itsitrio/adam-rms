/*
 * Which view a FullCalendar opens in.
 *
 * On a phone a month grid is too narrow to read (a day is about 45px wide), so below 768px calendars open in a list
 * of the next four weeks instead. Tablets and computers keep the view they had. When someone picks another view
 * with the calendar's buttons, that calendar opens in it next time on the same device (kept in localStorage, which
 * some browsers refuse, so every use of it is wrapped in try/catch).
 *
 * Usage: var view = calendarView("projectCalendar", "dayGridMonth", ["dayGridMonth", "timeGridWeek", "listYear"]);
 * then give FullCalendar view.initialView, view.views, view.height and view.datesSet, and view.buttons as the view
 * switcher (on a phone its List button is the four-week list).
 */
(function () {
    var STORAGE_PREFIX = "calendarView:";
    /** The list shown on phones: the next four weeks, from the start of this week */
    var PHONE_LIST = "listFourWeeks";

    function isPhone() {
        return !!(window.matchMedia && window.matchMedia("(max-width: 767.98px)").matches);
    }
    function saved(key) {
        try {
            return window.localStorage.getItem(STORAGE_PREFIX + key);
        } catch (e) {
            return null;
        }
    }
    function save(key, view) {
        try {
            window.localStorage.setItem(STORAGE_PREFIX + key, view);
        } catch (e) {
            //Private browsing or storage turned off: the calendar just opens in its usual view next time
        }
    }

    /**
     * @param {string} key Names the calendar, so each one remembers its own view
     * @param {string} defaultView The view it opens in on tablets and computers
     * @param {string[]} offered The views its buttons offer on tablets and computers
     * @param {number} height The calendar's height in pixels. The four-week list is as tall as its contents instead,
     *     so the page scrolls rather than a box inside it.
     */
    window.calendarView = function (key, defaultView, offered, height) {
        var phone = isPhone();
        //On a phone the List button is the four-week list; elsewhere the buttons are as offered
        var buttons = phone ? offered.filter(function (view) { return view.indexOf("list") !== 0; }).concat([PHONE_LIST]) : offered;
        var known = offered.concat([defaultView, PHONE_LIST]);
        var remembered = saved(key);
        var initialView = (remembered && known.indexOf(remembered) !== -1) ? remembered : (phone ? PHONE_LIST : defaultView);
        var changed = false;
        var heightFor = function (view) { return view === PHONE_LIST ? "auto" : height; };
        var currentHeight = heightFor(initialView);
        return {
            initialView: initialView,
            height: currentHeight,
            buttons: buttons.join(","),
            views: {
                listFourWeeks: {type: "list", duration: {weeks: 4}, buttonText: "List"}
            },
            /** FullCalendar's datesSet: remember the view once the person has changed it */
            datesSet: function (info) {
                if (info.view.type !== initialView) changed = true;
                if (changed) save(key, info.view.type);
                if (heightFor(info.view.type) !== currentHeight) {
                    currentHeight = heightFor(info.view.type);
                    info.view.calendar.setOption("height", currentHeight);
                }
            }
        };
    };
})();
