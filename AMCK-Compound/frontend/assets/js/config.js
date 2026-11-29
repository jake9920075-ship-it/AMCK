
(function (global) {
    global.AppConfig = {
        API_BASE_URL:
            global.AMCK_API_BASE ||
            https://amck-backend.onrender.com/backend/api
    };
})(globalThis);
