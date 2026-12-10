using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Forms;

namespace RamaLauncher {
    public class RoundedButton : Button {
        public Color FillColor { get; set; }
        public Color HoverColor { get; set; }
        public Color DisabledFillColor { get; set; }
        public int CornerRadius { get; set; }
        private bool isHovered = false;

        public RoundedButton() {
            FillColor = Color.FromArgb(2, 132, 199);
            HoverColor = Color.FromArgb(3, 105, 161);
            DisabledFillColor = Color.FromArgb(30, 41, 59);
            CornerRadius = 8;
            FlatStyle = FlatStyle.Flat;
            FlatAppearance.BorderSize = 0;
            ForeColor = Color.White;
            Cursor = Cursors.Hand;
            SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.UserPaint | ControlStyles.DoubleBuffer, true);
        }

        protected override void OnMouseEnter(EventArgs e) { isHovered = true; Invalidate(); base.OnMouseEnter(e); }
        protected override void OnMouseLeave(EventArgs e) { isHovered = false; Invalidate(); base.OnMouseLeave(e); }

        protected override void OnPaint(PaintEventArgs e) {
            e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
            e.Graphics.Clear(Parent != null ? Parent.BackColor : Color.FromArgb(15, 23, 42));

            Color bg = !Enabled ? DisabledFillColor : (isHovered ? HoverColor : FillColor);
            Color fg = !Enabled ? Color.FromArgb(100, 116, 139) : ForeColor;

            Rectangle rect = new Rectangle(0, 0, Width - 1, Height - 1);
            using (GraphicsPath path = CreateRoundedPath(rect, CornerRadius))
            using (SolidBrush brush = new SolidBrush(bg)) {
                e.Graphics.FillPath(brush, path);
                if (!Enabled) {
                    using (Pen border = new Pen(Color.FromArgb(51, 65, 85), 1)) {
                        e.Graphics.DrawPath(border, path);
                    }
                }
            }

            TextRenderer.DrawText(
                e.Graphics,
                Text,
                Font,
                rect,
                fg,
                TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.EndEllipsis
            );
        }

        private GraphicsPath CreateRoundedPath(Rectangle r, int radius) {
            int d = radius * 2;
            GraphicsPath path = new GraphicsPath();
            path.AddArc(r.X, r.Y, d, d, 180, 90);
            path.AddArc(r.Right - d, r.Y, d, d, 270, 90);
            path.AddArc(r.Right - d, r.Bottom - d, d, d, 0, 90);
            path.AddArc(r.X, r.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }
    }

    public class MainForm : Form {
        [DllImport("user32.dll")]
        private static extern bool SetProcessDPIAware();

        private float dpiScale = 1.0f;
        private TextBox txtPuerto;
        private RoundedButton btnGuardar;
        private RoundedButton btnIniciar;
        private RoundedButton btnDetener;
        private RoundedButton btnAbrir;
        private LinkLabel lnkLocal;
        private LinkLabel lnkLan;
        private Label lblCopiado;
        private Panel headerPanel;
        private Panel cardPanel;
        private System.Windows.Forms.Timer monitorTimer;

        private Process phpProcess;
        private StringBuilder phpErrorLog = new StringBuilder();
        private bool isRunning = false;
        private int currentPort = 8085;
        private string baseDir;
        private string portFile;
        private string lanIp = "127.0.0.1";

        private int S(int px) {
            return (int)Math.Round(px * dpiScale);
        }

        public MainForm() {
            using (Graphics g = CreateGraphics()) {
                dpiScale = g.DpiX / 96.0f;
            }

            AutoScaleMode = AutoScaleMode.None;
            baseDir = AppDomain.CurrentDomain.BaseDirectory;
            portFile = Path.Combine(baseDir, "puerto.txt");
            LoadSavedPort();
            lanIp = DetectLanIPv4();

            Text = "XOOCH · Sistema de Administración de Redes Comunitarias";
            ClientSize = new Size(S(520), S(394));
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            BackColor = Color.FromArgb(15, 23, 42);
            ForeColor = Color.FromArgb(248, 250, 252);
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);

            try {
                Icon appIcon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
                if (appIcon != null) this.Icon = appIcon;
            } catch { }

            BuildUI();
            UpdateUrls();
            UpdateStateUI(false);

            monitorTimer = new System.Windows.Forms.Timer();
            monitorTimer.Interval = 2000;
            monitorTimer.Tick += MonitorTimer_Tick;
            monitorTimer.Start();
        }

        private void BuildUI() {
            int marginX = S(22);
            int contentW = ClientSize.Width - (marginX * 2);

            headerPanel = new Panel {
                Location = new Point(0, 0),
                Size = new Size(ClientSize.Width, S(84)),
                BackColor = Color.FromArgb(11, 17, 32)
            };
            headerPanel.Paint += HeaderPanel_Paint;
            Controls.Add(headerPanel);

            cardPanel = new Panel {
                Location = new Point(marginX, S(100)),
                Size = new Size(contentW, S(136)),
                BackColor = Color.FromArgb(22, 33, 56)
            };
            cardPanel.Paint += (s, e) => {
                using (Pen p = new Pen(Color.FromArgb(51, 65, 85), 1)) {
                    e.Graphics.DrawRectangle(p, 0, 0, cardPanel.Width - 1, cardPanel.Height - 1);
                }
            };
            Controls.Add(cardPanel);

            int colLabelX = S(18);
            int colValueX = S(142);

            Label lblPuerto = new Label {
                Text = "PUERTO HTTP:",
                Location = new Point(colLabelX, S(21)),
                AutoSize = true,
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(148, 163, 184)
            };
            cardPanel.Controls.Add(lblPuerto);

            txtPuerto = new TextBox {
                Text = currentPort.ToString(),
                Location = new Point(colValueX, S(16)),
                Size = new Size(S(84), S(28)),
                Font = new Font("Consolas", 10.5f, FontStyle.Bold),
                BackColor = Color.FromArgb(11, 17, 32),
                ForeColor = Color.FromArgb(56, 189, 248),
                BorderStyle = BorderStyle.FixedSingle,
                TextAlign = HorizontalAlignment.Center
            };
            cardPanel.Controls.Add(txtPuerto);

            btnGuardar = new RoundedButton {
                Text = "Guardar",
                Location = new Point(txtPuerto.Right + S(12), S(15)),
                Size = new Size(S(96), S(29)),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                FillColor = Color.FromArgb(51, 65, 85),
                HoverColor = Color.FromArgb(71, 85, 105),
                CornerRadius = S(6)
            };
            btnGuardar.Click += BtnGuardar_Click;
            cardPanel.Controls.Add(btnGuardar);

            Label lblLocalTitle = new Label {
                Text = "Acceso Local:",
                Location = new Point(colLabelX, S(61)),
                AutoSize = true,
                Font = new Font("Segoe UI", 8.5f),
                ForeColor = Color.FromArgb(148, 163, 184)
            };
            cardPanel.Controls.Add(lblLocalTitle);

            lnkLocal = new LinkLabel {
                Location = new Point(colValueX, S(61)),
                AutoSize = true,
                Font = new Font("Consolas", 9.5f, FontStyle.Bold),
                LinkColor = Color.FromArgb(56, 189, 248),
                ActiveLinkColor = Color.White,
                VisitedLinkColor = Color.FromArgb(56, 189, 248)
            };
            lnkLocal.LinkClicked += (s, e) => { if (isRunning) OpenBrowser(); };
            cardPanel.Controls.Add(lnkLocal);

            Label lblLanTitle = new Label {
                Text = "Red Local:",
                Location = new Point(colLabelX, S(96)),
                AutoSize = true,
                Font = new Font("Segoe UI", 8.5f),
                ForeColor = Color.FromArgb(148, 163, 184)
            };
            cardPanel.Controls.Add(lblLanTitle);

            lnkLan = new LinkLabel {
                Location = new Point(colValueX, S(96)),
                AutoSize = true,
                Font = new Font("Consolas", 9.5f, FontStyle.Bold),
                LinkColor = Color.FromArgb(16, 185, 129),
                ActiveLinkColor = Color.White,
                VisitedLinkColor = Color.FromArgb(16, 185, 129)
            };
            lnkLan.LinkClicked += (s, e) => {
                try {
                    string urlToCopy = "http://" + lanIp + ":" + currentPort;
                    Clipboard.SetText(urlToCopy);
                    lblCopiado.Location = new Point(lnkLan.Right + S(10), S(97));
                    lblCopiado.Visible = true;
                    System.Windows.Forms.Timer t = new System.Windows.Forms.Timer { Interval = 1800 };
                    t.Tick += (ts, te) => { lblCopiado.Visible = false; t.Stop(); t.Dispose(); };
                    t.Start();
                } catch { }
            };
            cardPanel.Controls.Add(lnkLan);

            lblCopiado = new Label {
                Text = "¡Copiado!",
                AutoSize = true,
                Visible = false,
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                ForeColor = Color.FromArgb(16, 185, 129)
            };
            cardPanel.Controls.Add(lblCopiado);

            int gapButtons = S(16);
            int halfBtnW = (contentW - gapButtons) / 2;

            btnIniciar = new RoundedButton {
                Text = "▶  Iniciar Servidor",
                Location = new Point(marginX, S(254)),
                Size = new Size(halfBtnW, S(44)),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                FillColor = Color.FromArgb(16, 185, 129),
                HoverColor = Color.FromArgb(5, 150, 105),
                CornerRadius = S(8)
            };
            btnIniciar.Click += (s, e) => StartServer();
            Controls.Add(btnIniciar);

            btnDetener = new RoundedButton {
                Text = "■  Detener",
                Location = new Point(marginX + halfBtnW + gapButtons, S(254)),
                Size = new Size(halfBtnW, S(44)),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                FillColor = Color.FromArgb(220, 38, 38),
                HoverColor = Color.FromArgb(185, 28, 28),
                CornerRadius = S(8)
            };
            btnDetener.Click += (s, e) => StopServer();
            Controls.Add(btnDetener);

            btnAbrir = new RoundedButton {
                Text = "Abrir XOOCH",
                Location = new Point(marginX, S(312)),
                Size = new Size(contentW, S(44)),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                FillColor = Color.FromArgb(2, 132, 199),
                HoverColor = Color.FromArgb(3, 105, 161),
                CornerRadius = S(8)
            };
            btnAbrir.Click += (s, e) => {
                if (!isRunning) StartServer();
                if (isRunning) OpenBrowser();
            };
            Controls.Add(btnAbrir);

            Label lblFooter = new Label {
                Text = "Colectivo Yum Kaax · Software Libre",
                Location = new Point(marginX, S(367)),
                Size = new Size(S(240), S(20)),
                Font = new Font("Segoe UI", 7.8f),
                ForeColor = Color.FromArgb(100, 116, 139)
            };
            Controls.Add(lblFooter);

            Label lblVersion = new Label {
                Text = "PHP Portable · RouterOS v7",
                Location = new Point(ClientSize.Width - marginX - S(215), S(367)),
                Size = new Size(S(215), S(20)),
                TextAlign = ContentAlignment.TopRight,
                Font = new Font("Consolas", 7.8f),
                ForeColor = Color.FromArgb(100, 116, 139)
            };
            Controls.Add(lblVersion);
        }

        private void HeaderPanel_Paint(object sender, PaintEventArgs e) {
            Graphics g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;

            using (Pen borderPen = new Pen(Color.FromArgb(30, 41, 59), 1)) {
                g.DrawLine(borderPen, 0, headerPanel.Height - 1, headerPanel.Width, headerPanel.Height - 1);
            }

            PointF pLeft = new PointF(S(28), S(42));
            PointF pTop  = new PointF(S(52), S(27));
            PointF pBot  = new PointF(S(52), S(57));

            using (Pen linkPen = new Pen(Color.FromArgb(56, 189, 248), 2.2f * dpiScale)) {
                g.DrawLine(linkPen, pLeft, pTop);
                g.DrawLine(linkPen, pLeft, pBot);
            }
            float r1 = S(5);
            float r2 = S(4);
            using (SolidBrush cyanBrush = new SolidBrush(Color.FromArgb(56, 189, 248)))
            using (SolidBrush emeraldBrush = new SolidBrush(Color.FromArgb(16, 185, 129))) {
                g.FillEllipse(cyanBrush, pLeft.X - r1, pLeft.Y - r1, r1 * 2, r1 * 2);
                g.FillEllipse(emeraldBrush, pTop.X - r2, pTop.Y - r2, r2 * 2, r2 * 2);
                g.FillEllipse(cyanBrush, pBot.X - r2, pBot.Y - r2, r2 * 2, r2 * 2);
            }

            using (Font titleFont = new Font("Consolas", 15f, FontStyle.Bold))
            using (Font subFont = new Font("Segoe UI", 8.5f))
            using (SolidBrush whiteBrush = new SolidBrush(Color.White))
            using (SolidBrush subBrush = new SolidBrush(Color.FromArgb(148, 163, 184))) {
                g.DrawString("XOOCH", titleFont, whiteBrush, S(68), S(18));
                g.DrawString("Administración de Redes", subFont, subBrush, S(69), S(46));
            }

            int pillW = S(122);
            int pillH = S(30);
            Rectangle pillRect = new Rectangle(headerPanel.Width - S(22) - pillW, S(27), pillW, pillH);
            Color pillBg = isRunning ? Color.FromArgb(20, 83, 45) : Color.FromArgb(69, 10, 10);
            Color pillBorder = isRunning ? Color.FromArgb(16, 185, 129) : Color.FromArgb(239, 68, 68);
            Color dotColor = isRunning ? Color.FromArgb(52, 211, 153) : Color.FromArgb(248, 113, 113);
            string statusText = isRunning ? "EN LÍNEA" : "DETENIDO";

            using (GraphicsPath pillPath = new GraphicsPath()) {
                int r = S(15);
                pillPath.AddArc(pillRect.X, pillRect.Y, r, r, 180, 90);
                pillPath.AddArc(pillRect.Right - r, pillRect.Y, r, r, 270, 90);
                pillPath.AddArc(pillRect.Right - r, pillRect.Bottom - r, r, r, 0, 90);
                pillPath.AddArc(pillRect.X, pillRect.Bottom - r, r, r, 90, 90);
                pillPath.CloseFigure();

                using (SolidBrush b = new SolidBrush(pillBg)) g.FillPath(b, pillPath);
                using (Pen p = new Pen(pillBorder, 1)) g.DrawPath(p, pillPath);
            }

            int dotSz = S(8);
            using (SolidBrush dotB = new SolidBrush(dotColor)) {
                g.FillEllipse(dotB, pillRect.X + S(13), pillRect.Y + (pillH - dotSz) / 2, dotSz, dotSz);
            }
            using (Font stFont = new Font("Consolas", 8.5f, FontStyle.Bold))
            using (SolidBrush txtB = new SolidBrush(dotColor)) {
                g.DrawString(statusText, stFont, txtB, pillRect.X + S(27), pillRect.Y + S(7));
            }
        }

        private void LoadSavedPort() {
            try {
                if (File.Exists(portFile)) {
                    int p;
                    if (int.TryParse(File.ReadAllText(portFile).Trim(), out p) && p >= 1024 && p <= 65535) {
                        currentPort = p;
                    }
                }
            } catch { }
        }

        private void BtnGuardar_Click(object sender, EventArgs e) {
            int nuevoPuerto;
            if (!int.TryParse(txtPuerto.Text.Trim(), out nuevoPuerto) || nuevoPuerto < 1024 || nuevoPuerto > 65535) {
                MessageBox.Show("Ingresa un puerto válido entre 1024 y 65535.", "Puerto inválido", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                txtPuerto.Text = currentPort.ToString();
                return;
            }
            currentPort = nuevoPuerto;
            try { File.WriteAllText(portFile, currentPort.ToString()); } catch { }
            UpdateUrls();

            if (isRunning) {
                StopServer();
                StartServer();
            } else {
                MessageBox.Show("Puerto " + currentPort + " guardado correctamente.", "XOOCH", MessageBoxButtons.OK, MessageBoxIcon.Information);
            }
        }

        private string FindPhpExecutable() {
            string phpDir = Path.Combine(baseDir, "php");
            if (Directory.Exists(phpDir)) {
                string direct = Path.Combine(phpDir, "php.exe");
                if (File.Exists(direct)) return direct;
                try {
                    string[] matches = Directory.GetFiles(phpDir, "php.exe", SearchOption.AllDirectories);
                    if (matches.Length > 0) return matches[0];
                } catch { }
            }
            try {
                string[] allMatches = Directory.GetFiles(baseDir, "php.exe", SearchOption.AllDirectories);
                if (allMatches.Length > 0) return allMatches[0];
            } catch { }
            return null;
        }

        private string FindWebRoot() {
            string ramaSub = Path.Combine(baseDir, "xooch");
            if (File.Exists(Path.Combine(ramaSub, "fichas.php")) || Directory.Exists(ramaSub)) return ramaSub;
            if (File.Exists(Path.Combine(baseDir, "fichas.php"))) return baseDir;
            return baseDir;
        }

        private void CleanupOrphanPhpProcesses() {
            try {
                foreach (Process p in Process.GetProcessesByName("php")) {
                    try {
                        string exe = p.MainModule.FileName;
                        if (!string.IsNullOrEmpty(exe) && exe.StartsWith(baseDir, StringComparison.OrdinalIgnoreCase)) {
                            p.Kill();
                            p.WaitForExit(1000);
                        }
                    } catch { }
                }
            } catch { }
        }

        private void StartServer() {
            if (isRunning) return;

            string phpExe = FindPhpExecutable();
            if (string.IsNullOrEmpty(phpExe)) {
                MessageBox.Show("No se encontró php.exe dentro de " + Path.Combine(baseDir, "php"), "Error de inicio", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            CleanupOrphanPhpProcesses();

            string webRoot = FindWebRoot();
            string phpDir = Path.GetDirectoryName(phpExe);
            string phpIni = Path.Combine(phpDir, "php.ini");

            string routerFile = Path.Combine(webRoot, "router.php");
            if (!File.Exists(routerFile)) {
                string altRouter = Path.Combine(baseDir, "router.php");
                routerFile = File.Exists(altRouter) ? altRouter : null;
            }

            StringBuilder argBuilder = new StringBuilder();
            if (File.Exists(phpIni)) {
                argBuilder.AppendFormat("-c \"{0}\" ", phpIni);
            }
            argBuilder.AppendFormat("-S 0.0.0.0:{0} -t \"{1}\"", currentPort, webRoot);
            if (!string.IsNullOrEmpty(routerFile)) {
                argBuilder.AppendFormat(" \"{0}\"", routerFile);
            }

            phpErrorLog.Length = 0;

            try {
                ProcessStartInfo psi = new ProcessStartInfo {
                    FileName = phpExe,
                    Arguments = argBuilder.ToString(),
                    WorkingDirectory = phpDir,
                    UseShellExecute = false,
                    CreateNoWindow = true,
                    RedirectStandardError = true,
                    RedirectStandardOutput = true,
                    WindowStyle = ProcessWindowStyle.Hidden
                };

                phpProcess = new Process();
                phpProcess.StartInfo = psi;
                phpProcess.ErrorDataReceived += (s, ev) => {
                    if (!string.IsNullOrEmpty(ev.Data)) {
                        lock (phpErrorLog) {
                            if (phpErrorLog.Length < 1200) phpErrorLog.AppendLine(ev.Data);
                        }
                    }
                };
                phpProcess.OutputDataReceived += (s, ev) => { };

                phpProcess.Start();
                phpProcess.BeginErrorReadLine();
                phpProcess.BeginOutputReadLine();

                Thread.Sleep(450);

                if (phpProcess.HasExited) {
                    int exitCode = phpProcess.ExitCode;
                    string errText;
                    lock (phpErrorLog) {
                        errText = phpErrorLog.ToString().Trim();
                    }
                    phpProcess = null;
                    UpdateStateUI(false);

                    string msg = "El servidor PHP se cerró inmediatamente (código " + exitCode + ").";
                    if (!string.IsNullOrEmpty(errText)) {
                        msg += "\n\nDetalle de PHP:\n" + errText;
                    } else {
                        msg += "\n\nVerifica que el puerto " + currentPort + " no esté ocupado por otro programa o prueba cambiando el puerto a 8086.";
                    }
                    MessageBox.Show(msg, "Error al iniciar PHP", MessageBoxButtons.OK, MessageBoxIcon.Error);
                    return;
                }

                UpdateStateUI(true);
            } catch (Exception ex) {
                phpProcess = null;
                UpdateStateUI(false);
                MessageBox.Show("No se pudo iniciar el servidor portátil:\n" + ex.Message, "Error", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        private void StopServer() {
            try {
                if (phpProcess != null && !phpProcess.HasExited) {
                    phpProcess.Kill();
                    phpProcess.WaitForExit(1500);
                }
            } catch { }
            phpProcess = null;
            CleanupOrphanPhpProcesses();
            UpdateStateUI(false);
        }

        private void MonitorTimer_Tick(object sender, EventArgs e) {
            if (isRunning && (phpProcess == null || phpProcess.HasExited)) {
                string errText;
                lock (phpErrorLog) {
                    errText = phpErrorLog.ToString().Trim();
                }
                phpProcess = null;
                UpdateStateUI(false);
                if (!string.IsNullOrEmpty(errText)) {
                    MessageBox.Show("El servidor PHP se detuvo:\n\n" + errText, "Aviso XOOCH", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                }
            }
        }

        private void UpdateStateUI(bool running) {
            isRunning = running;
            btnIniciar.Enabled = !running;
            btnDetener.Enabled = running;
            UpdateUrls();
            headerPanel.Invalidate();
        }

        private void UpdateUrls() {
            lnkLocal.Text = "http://127.0.0.1:" + currentPort;
            lnkLan.Text = isRunning
                ? "http://" + lanIp + ":" + currentPort + " (copiar)"
                : "Servidor apagado";
            lnkLan.Enabled = isRunning;
        }

        private void OpenBrowser() {
            try {
                string webRoot = FindWebRoot();
                string entry = File.Exists(Path.Combine(webRoot, "fichas.php")) ? "/fichas.php" : "/";
                Process.Start(new ProcessStartInfo {
                    FileName = "http://127.0.0.1:" + currentPort + entry,
                    UseShellExecute = true
                });
            } catch { }
        }

        private string DetectLanIPv4() {
            try {
                foreach (NetworkInterface ni in NetworkInterface.GetAllNetworkInterfaces()) {
                    if (ni.OperationalStatus != OperationalStatus.Up) continue;
                    if (ni.NetworkInterfaceType == NetworkInterfaceType.Loopback) continue;
                    foreach (UnicastIPAddressInformation ip in ni.GetIPProperties().UnicastAddresses) {
                        if (ip.Address.AddressFamily == AddressFamily.InterNetwork) {
                            string s = ip.Address.ToString();
                            if (!s.StartsWith("169.254.")) return s;
                        }
                    }
                }
            } catch { }
            return "127.0.0.1";
        }

        protected override void OnFormClosing(FormClosingEventArgs e) {
            if (isRunning) {
                StopServer();
            }
            base.OnFormClosing(e);
        }

        [STAThread]
        static void Main() {
        System.AppDomain.CurrentDomain.ProcessExit += delegate { RespaldarDatosAlCerrar(); };
        System.EventHandler _xoochIdleInit = null;
        _xoochIdleInit = delegate {
            System.Windows.Forms.Application.Idle -= _xoochIdleInit;
            foreach (System.Windows.Forms.Form _f in System.Windows.Forms.Application.OpenForms) {
                AplicarLogoEnEncabezado(_f);
                ConfigurarAutoAbrirWeb(_f);
            }
        };
        System.Windows.Forms.Application.Idle += _xoochIdleInit;
            try { SetProcessDPIAware(); } catch { }
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.Run(new MainForm());
        }
    
    private static void AplicarLogoEnEncabezado(System.Windows.Forms.Control root)
    {
        try
        {
            if (root == null) return;
            string p = System.IO.Path.Combine(AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\'), "logo_xooch_header.png");
            if (!System.IO.File.Exists(p)) return;

            System.Drawing.Image imgCopy = null;
            using (var fs = new System.IO.FileStream(p, System.IO.FileMode.Open, System.IO.FileAccess.Read))
            using (var tmp = System.Drawing.Image.FromStream(fs))
            {
                imgCopy = new System.Drawing.Bitmap(tmp);
            }
            if (imgCopy == null) return;

            var allCtrls = new System.Collections.Generic.List<System.Windows.Forms.Control>();
            System.Action<System.Windows.Forms.Control> collect = null;
            collect = delegate(System.Windows.Forms.Control c)
            {
                allCtrls.Add(c);
                foreach (System.Windows.Forms.Control ch in c.Controls) collect(ch);
            };
            collect(root);

            System.Windows.Forms.Control detBadge = null;
            foreach (var c in allCtrls)
            {
                string t = (c.Text ?? "").Trim();
                if (t.IndexOf("DETENIDO", System.StringComparison.OrdinalIgnoreCase) >= 0 ||
                    t.IndexOf("ACTIVO", System.StringComparison.OrdinalIgnoreCase) >= 0 ||
                    t.IndexOf("INICIADO", System.StringComparison.OrdinalIgnoreCase) >= 0)
                {
                    detBadge = c;
                    if (c.Parent != null && c.Parent != root && c.Parent.Width < 240 && c.Parent.Height < 80)
                    {
                        detBadge = c.Parent;
                    }
                    break;
                }
            }

            System.Windows.Forms.Control headerPanel = (detBadge != null && detBadge.Parent != null) ? detBadge.Parent : root;
            int maxRight = (detBadge != null) ? (detBadge.Left - 14) : 420;
            if (maxRight < 300) maxRight = 405;

            int coverW = maxRight - 10;
            int coverH = 88;

            if (headerPanel.Controls.Find("xoochHeaderCoverPanel", false).Length == 0)
            {
                System.Drawing.Color bg = System.Drawing.Color.Empty;
                var cur = headerPanel;
                while (cur != null)
                {
                    if (cur.BackColor.A == 255 && cur.BackColor != System.Drawing.Color.Transparent && cur.BackColor != System.Drawing.SystemColors.Control)
                    {
                        bg = cur.BackColor;
                        break;
                    }
                    cur = cur.Parent;
                }
                if (bg.IsEmpty) bg = System.Drawing.Color.FromArgb(11, 17, 30);

                // Tomar el color exacto del fondo del encabezado en pantalla para integración invisible
                try
                {
                    int sampleX = System.Math.Min(maxRight - 4, System.Math.Max(20, headerPanel.ClientSize.Width / 2));
                    System.Drawing.Point ptScreen = headerPanel.PointToScreen(new System.Drawing.Point(sampleX, 12));
                    using (var bmpPx = new System.Drawing.Bitmap(1, 1))
                    using (var gPx = System.Drawing.Graphics.FromImage(bmpPx))
                    {
                        gPx.CopyFromScreen(ptScreen, System.Drawing.Point.Empty, new System.Drawing.Size(1, 1));
                        System.Drawing.Color px = bmpPx.GetPixel(0, 0);
                        if (px.R < 45 && px.G < 55 && px.B < 75)
                        {
                            bg = px;
                        }
                    }
                }
                catch { }

                var cover = new System.Windows.Forms.Panel();
                cover.Name = "xoochHeaderCoverPanel";
                cover.BackColor = bg;
                cover.Location = new System.Drawing.Point(10, 8);
                cover.Size = new System.Drawing.Size(coverW, coverH);

                var pb = new System.Windows.Forms.PictureBox();
                pb.Name = "xoochHeaderLogoBox";
                pb.Image = imgCopy;
                pb.SizeMode = System.Windows.Forms.PictureBoxSizeMode.Zoom;
                pb.BackColor = System.Drawing.Color.Transparent;
                pb.Location = new System.Drawing.Point(2, 7);
                pb.Size = new System.Drawing.Size(System.Math.Min(390, coverW - 4), 76);

                cover.Controls.Add(pb);
                headerPanel.Controls.Add(cover);
                cover.BringToFront();
            }
        }
        catch { }
    }

    private static void RespaldarDatosAlCerrar()
    {
        try
        {
            string php = @"C:\XOOCH\php\php.exe";
            string initScript = @"C:\XOOCH\xooch\xooch_auto_init.php";
            if (System.IO.File.Exists(php) && System.IO.File.Exists(initScript))
            {
                var psi = new System.Diagnostics.ProcessStartInfo();
                psi.FileName = php;
                psi.Arguments = "-r \"require_once 'C:\\\\XOOCH\\\\xooch\\\\xooch_auto_init.php'; xooch_ejecutar_respaldo('cierre_app');\"";
                psi.CreateNoWindow = true;
                psi.UseShellExecute = false;
                var pr = System.Diagnostics.Process.Start(psi);
                if (pr != null) pr.WaitForExit(3500);
            }
        }
        catch { }
    }

    private static void ConfigurarAutoAbrirWeb(System.Windows.Forms.Control root)
    {
        try
        {
            if (root == null) return;
            var allCtrls = new System.Collections.Generic.List<System.Windows.Forms.Control>();
            System.Action<System.Windows.Forms.Control> collect = null;
            collect = delegate(System.Windows.Forms.Control c)
            {
                allCtrls.Add(c);
                foreach (System.Windows.Forms.Control ch in c.Controls) collect(ch);
            };
            collect(root);

            System.Windows.Forms.Button btnIniciar = null;
            System.Windows.Forms.Control portInput = null;

            foreach (var c in allCtrls)
            {
                string t = (c.Text ?? "").Trim();
                if (c is System.Windows.Forms.Button && t.IndexOf("Iniciar Servidor", System.StringComparison.OrdinalIgnoreCase) >= 0)
                {
                    btnIniciar = (System.Windows.Forms.Button)c;
                }
                else if ((c is System.Windows.Forms.TextBox || c is System.Windows.Forms.NumericUpDown) && c.Top < 260)
                {
                    int pVal = 0;
                    if (int.TryParse(t, out pVal) && pVal >= 80 && pVal <= 65535)
                    {
                        portInput = c;
                    }
                }
            }

            if (btnIniciar != null && (btnIniciar.Tag as string) != "xooch_auto_open_hooked")
            {
                btnIniciar.Tag = "xooch_auto_open_hooked";
                btnIniciar.Click += delegate
                {
                    int intentos = 0;
                    var timer = new System.Windows.Forms.Timer();
                    timer.Interval = 400;
                    timer.Tick += delegate
                    {
                        intentos++;
                        int puerto = 8085;
                        if (portInput != null)
                        {
                            int parsed = 0;
                            if (int.TryParse((portInput.Text ?? "").Trim(), out parsed) && parsed >= 80 && parsed <= 65535)
                            {
                                puerto = parsed;
                            }
                        }

                        bool listo = false;
                        try
                        {
                            using (var tcp = new System.Net.Sockets.TcpClient())
                            {
                                var ar = tcp.BeginConnect("127.0.0.1", puerto, null, null);
                                if (ar.AsyncWaitHandle.WaitOne(150))
                                {
                                    tcp.EndConnect(ar);
                                    listo = true;
                                }
                            }
                        }
                        catch { }

                        if (listo || intentos >= 6)
                        {
                            timer.Stop();
                            timer.Dispose();
                            if (listo)
                            {
                                try
                                {
                                    var psi = new System.Diagnostics.ProcessStartInfo("http://127.0.0.1:" + puerto);
                                    psi.UseShellExecute = true;
                                    System.Diagnostics.Process.Start(psi);
                                }
                                catch { }
                            }
                        }
                    };
                    timer.Start();
                };
            }
        }
        catch { }
    }
}
}