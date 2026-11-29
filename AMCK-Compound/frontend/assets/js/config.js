(function (global) {
    global.AppConfig = {
        API_BASE_URL:
            global.AMCK_API_BASE ||
            "https://amck-2.onrender.com/api"
    };
})(globalThis);
