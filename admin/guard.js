// 防止後台被嵌入其他網站的 iframe（點擊劫持）
if (window.top !== window.self) { document.documentElement.style.display = 'none'; window.top.location = window.self.location; }
