/* Местное время города: считаем по часам компьютера в часовом поясе города.
   Обновляем локально раз в 2 секунды, без запросов к серверу. */
(function () {
  var clocks = document.querySelectorAll('.localtime');
  if (!clocks.length) { return; }

  var pad = function (n) { return (n < 10 ? '0' : '') + n; };

  var fmt = function (el) {
    var tz = el.getAttribute('data-tz');
    var off = parseInt(el.getAttribute('data-offset') || '0', 10);
    var now = new Date();
    if (tz) {
      try {
        return new Intl.DateTimeFormat('ru-RU', {
          timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
        }).format(now);
      } catch (e) { /* браузер не знает зону — считаем по смещению UTC */ }
    }
    var u = new Date(now.getTime() + off * 1000);
    return pad(u.getUTCHours()) + ':' + pad(u.getUTCMinutes());
  };

  var tick = function () {
    for (var i = 0; i < clocks.length; i++) {
      clocks[i].textContent = fmt(clocks[i]);
    }
  };

  tick();
  setInterval(tick, 2000);
})();
