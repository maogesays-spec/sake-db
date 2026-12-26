// 綁定驗證碼用的 QR code：在瀏覽器裡畫，密鑰不會送到任何外部服務
// 使用本站已有的 qrcode 程式（MIT）。載入失敗時，畫面上仍有文字金鑰可以手動輸入
import { toCanvas } from '/admin/vendor/chunks/qrcode.js';
const c = document.getElementById('qr');
if (c) toCanvas(c, c.dataset.uri, { width: 240, margin: 4 });
