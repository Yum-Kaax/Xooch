using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Threading;
using System.Windows.Forms;

public class RamaLauncher : Form
{
    private Process phpProcess;
    private Button btnStart, btnStop, btnOpen, btnPort;
    private TextBox txtPort;
    private Label lblStatus, lblLan, lblBrand;
    private NotifyIcon trayIcon;
    private string baseDir = AppDomain.CurrentDomain.BaseDirectory;
    private string portFile;

    public RamaLauncher()
    {
        portFile = Path.Combine(baseDir, @"php\port.ini");

        this.Text = "R.A.M.A. - Modo Fichas Portátil";
        this.Size = new Size(390, 265);
        this.FormBorderStyle = FormBorderStyle.FixedSingle;
        this.MaximizeBox = false;
        this.StartPosition = FormStartPosition.CenterScreen;
        this.BackColor = Color.FromArgb(245, 247, 250);

        lblBrand = new Label()
        {
            Text = "R.A.M.A. | Servidor Portátil de Fichas",
            Font = new Font("Segoe UI", 10.5f, FontStyle.Bold),
            ForeColor = Color.FromArgb(20, 83, 45),
            Location = new Point(20, 15),
            AutoSize = true
        };

        Label lblP = new Label() { Text = "Puerto:", Font = new Font("Segoe UI", 9.5f), Location = new Point(20, 52), AutoSize = true };
        txtPort = new TextBox() { Text = LeerPuerto(), Font = new Font("Segoe UI", 9.5f), Location = new Point(75, 49), Width = 60 };
        btnPort = new Button() { Text = "Guardar", Font = new Font("Segoe UI", 8.5f), Location = new Point(142, 48), Width = 68, Height = 25 };

        lblStatus = new Label()
        {
            Text = "● Detenido",
            Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
            ForeColor = Color.Firebrick,
            Location = new Point(235, 52),
            AutoSize = true
        };

        lblLan = new Label()
        {
            Text = "Red local: Servidor apagado",
            Font = new Font("Segoe UI", 8.5f),
            ForeColor = Color.DimGray,
            Location = new Point(20, 86),
            AutoSize = true
        };

        btnStart = new Button()
        {
            Text = "Iniciar Servidor",
            Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
            BackColor = Color.FromArgb(22, 163, 74),
            ForeColor = Color.White,
            FlatStyle = FlatStyle.Flat,
            Location = new Point(20, 118),
            Width = 165,
            Height = 38
        };

        btnStop = new Button()
        {
            Text = "Detener",
            Font = new Font("Segoe UI", 9.5f),
            Location = new Point(195, 118),
            Width = 165,
            Height = 38,
            Enabled = false
        };

        btnOpen = new Button()
        {
            Text = "Abrir R.A.M.A. Fichas en Navegador",
            Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
            Location = new Point(20, 166),
            Width = 340,
            Height = 40,
            Enabled = false
        };

        btnPort.Click += (s, e) => { GuardarPuerto(); MessageBox.Show("Puerto guardado en port.ini", "R.A.M.A.", MessageBoxButtons.OK, MessageBoxIcon.Information); };
        btnStart.Click += (s, e) => IniciarServidor();
        btnStop.Click += (s, e) => DetenerServidor();
        btnOpen.Click += (s, e) => AbrirNavegador();

        this.Controls.AddRange(new Control[] { lblBrand, lblP, txtPort, btnPort, lblStatus, lblLan, btnStart, btnStop, btnOpen });

        ContextMenu trayMenu = new ContextMenu();
        trayMenu.MenuItems.Add("Abrir ventana", (s, e) => RestaurarVentana());
        trayMenu.MenuItems.Add("Abrir panel web", (s, e) => { if (btnOpen.Enabled) AbrirNavegador(); });
        trayMenu.MenuItems.Add("-");
        trayMenu.MenuItems.Add("Salir y detener", (s, e) => { DetenerServidor(); Application.Exit(); });

        trayIcon = new NotifyIcon()
        {
            Icon = SystemIcons.Shield,
            Text = "R.A.M.A. Fichas Portátil",
            ContextMenu = trayMenu,
            Visible = true
        };
        trayIcon.DoubleClick += (s, e) => RestaurarVentana();

        this.Resize += (s, e) => { if (this.WindowState == FormWindowState.Minimized) this.Hide(); };
        this.FormClosing += (s, e) => { DetenerServidor(); trayIcon.Visible = false; };
    }

    private void RestaurarVentana()
    {
        this.Show();
        this.WindowState = FormWindowState.Normal;
        this.Activate();
    }

    private string LeerPuerto()
    {
        if (File.Exists(portFile))
        {
            string p = File.ReadAllText(portFile).Trim();
            if (!string.IsNullOrEmpty(p)) return p;
        }
        return "8085";
    }

    private void GuardarPuerto()
    {
        int p;
        if (!int.TryParse(txtPort.Text.Trim(), out p) || p < 80 || p > 65535)
        {
            MessageBox.Show("Ingresa un puerto válido (ej. 8085).", "Puerto inválido", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            txtPort.Text = "8085";
        }
        Directory.CreateDirectory(Path.GetDirectoryName(portFile));
        File.WriteAllText(portFile, txtPort.Text.Trim());
    }

    private void IniciarServidor()
    {
        GuardarPuerto();
        string port = txtPort.Text.Trim();
        string phpExe = Path.Combine(baseDir, @"php\r-php.exe");
        string phpIni = Path.Combine(baseDir, @"php\php.ini");
        string webRoot = Path.Combine(baseDir, "rama");

        if (!File.Exists(phpExe) || !Directory.Exists(webRoot))
        {
            MessageBox.Show("No se encontró 'php\\r-php.exe' o la carpeta 'rama'.", "Error de estructura", MessageBoxButtons.OK, MessageBoxIcon.Error);
            return;
        }

        DetenerProcesosPrevios();

        phpProcess = new Process();
        phpProcess.StartInfo.FileName = phpExe;
        phpProcess.StartInfo.Arguments = string.Format("-S 0.0.0.0:{0} -t \"{1}\" -c \"{2}\"", port, webRoot, phpIni);
        phpProcess.StartInfo.WorkingDirectory = Path.Combine(baseDir, "php");
        phpProcess.StartInfo.CreateNoWindow = true;
        phpProcess.StartInfo.UseShellExecute = false;
        phpProcess.Start();

        if (VerificarServidorActivo(port))
        {
            string ip = ObtenerIPLocal();
            lblStatus.Text = "● En línea";
            lblStatus.ForeColor = Color.FromArgb(22, 163, 74);
            lblLan.Text = string.Format("Acceso LAN: http://{0}:{1}/", ip, port);

            btnStart.Enabled = false;
            txtPort.Enabled = false;
            btnPort.Enabled = false;
            btnStop.Enabled = true;
            btnOpen.Enabled = true;
            AbrirNavegador();
        }
        else
        {
            DetenerServidor();
            MessageBox.Show("El servidor no respondió en el puerto " + port + ". Prueba con otro puerto (ej. 8090).", "Aviso", MessageBoxButtons.OK, MessageBoxIcon.Warning);
        }
    }

    private bool VerificarServidorActivo(string port)
    {
        string url = string.Format("http://127.0.0.1:{0}/server.html", port);
        for (int i = 0; i < 10; i++)
        {
            try
            {
                using (WebClient wc = new WebClient())
                {
                    string html = wc.DownloadString(url);
                    if (html.Contains("serverOK")) return true;
                }
            }
            catch { }
            Thread.Sleep(250);
        }
        return false;
    }

    private void AbrirNavegador()
    {
        Process.Start(string.Format("http://127.0.0.1:{0}/", txtPort.Text.Trim()));
    }

    private void DetenerServidor()
    {
        DetenerProcesosPrevios();
        lblStatus.Text = "● Detenido";
        lblStatus.ForeColor = Color.Firebrick;
        lblLan.Text = "Red local: Servidor apagado";

        btnStart.Enabled = true;
        txtPort.Enabled = true;
        btnPort.Enabled = true;
        btnStop.Enabled = false;
        btnOpen.Enabled = false;
    }

    private void DetenerProcesosPrevios()
    {
        try { if (phpProcess != null && !phpProcess.HasExited) phpProcess.Kill(); } catch { }
        foreach (var proc in Process.GetProcessesByName("r-php"))
        {
            try { proc.Kill(); } catch { }
        }
    }

    private string ObtenerIPLocal()
    {
        foreach (var ip in Dns.GetHostEntry(Dns.GetHostName()).AddressList)
            if (ip.AddressFamily == AddressFamily.InterNetwork) return ip.ToString();
        return "127.0.0.1";
    }

    [STAThread]
    static void Main()
    {
        Application.EnableVisualStyles();
        Application.Run(new RamaLauncher());
    }
}